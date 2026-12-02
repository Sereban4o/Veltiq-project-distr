<?php

namespace App\Extensions\Mail\Services;

use App\Events\MailMessageCreated;
use App\Models\MailAccount;
use App\Models\MailAttachment;
use App\Models\MailMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pulls incoming messages from the user's IMAP/POP server and stores them in
 * the local mailbox (inbox folder), de-duplicating by remote identifier.
 */
class MailSyncService
{
    /**
     * How many new messages one run imports at most. A sync keeps walking the
     * server list from newest to oldest until nothing new is left; the cap only
     * keeps a single HTTP request (the "sync" button) or a cron tick bounded.
     */
    private const DEFAULT_IMPORT_LIMIT = 200;

    /** `--full` (and the manual button) walks the whole server mailbox. */
    private const FULL_IMPORT_LIMIT = 20000;

    public function __construct(
        private MimeParser $parser,
        private MailRuleApplier $rules,
        private MailThreadResolver $threads,
    ) {
    }

    /** `subject` column holds an RFC 5322 header line (998 bytes). */
    private const SUBJECT_LIMIT = 998;

    /** `from_email`, `from_name`, `message_id`, `in_reply_to`, `uid`. */
    private const HEADER_LIMIT = 512;

    /**
     * @return array{stored:int, removed:int, failed:int} stored = newly imported
     *         messages, removed = messages that disappeared on the server,
     *         failed = messages the server sent but that could not be stored
     */
    public function sync(MailAccount $account, bool $full = false): array
    {
        $limit = $full ? self::FULL_IMPORT_LIMIT : self::DEFAULT_IMPORT_LIMIT;

        $items = $account->incoming_protocol === MailAccount::PROTOCOL_POP
            ? $this->fetchFromPop($account, $limit)
            : $this->fetchFromImap($account, $limit);

        $stored = 0;
        $failed = 0;
        foreach ($items['messages'] as $item) {
            try {
                if ($this->storeRaw($account, $item['raw'], $item['remote_uid'] ?? null)) {
                    $stored++;
                }
            } catch (Throwable $e) {
                // One malformed letter must not stop the rest of the mailbox.
                $failed++;
                Log::warning('Mail sync skipped a message', [
                    'account_id' => $account->id,
                    'remote_uid' => $item['remote_uid'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Messages deleted on the server must not linger in the local inbox. A
        // POP3 mailbox has no stable message list (numbers are session-scoped),
        // so it reports `null` and never prunes.
        $removed = $items['remote_uids'] !== null
            ? $this->pruneMissing($account, $items['remote_uids'])
            : 0;

        $account->forceFill([
            'last_synced_at' => now(),
            'last_sync_error' => null,
        ])->save();

        return ['stored' => $stored, 'removed' => $removed, 'failed' => $failed];
    }

    /**
     * Moves inbox messages whose remote identifier is gone into the local trash:
     * the letter is out of the inbox but recoverable, and the trash still knows
     * the remote uid in case it is restored on the server.
     *
     * @param  list<string>  $remoteUids  identifiers currently present on the server
     */
    public function pruneMissing(MailAccount $account, array $remoteUids, ?int $userId = null): int
    {
        $present = array_flip(array_map('strval', $remoteUids));

        $query = MailMessage::query()
            ->where('mail_account_id', $account->id)
            ->where('folder', MailMessage::FOLDER_INBOX)
            ->whereNotNull('remote_uid')
            ->where('remote_uid', '!=', '');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $candidates = $query->get(['id', 'remote_uid']);
        $stale = [];

        foreach ($candidates as $candidate) {
            if (! isset($present[(string) $candidate->remote_uid])) {
                $stale[] = (int) $candidate->id;
            }
        }

        if ($stale === []) {
            return 0;
        }

        // Chunked update: a large mailbox must not overflow the parameter list.
        // `mail_folder_id` is cleared, otherwise the message would stay filed in
        // a custom folder and never show up in the trash listing.
        foreach (array_chunk($stale, 500) as $chunk) {
            MailMessage::whereIn('id', $chunk)->update([
                'folder' => MailMessage::FOLDER_TRASH,
                'mail_folder_id' => null,
                'updated_at' => now(),
            ]);
        }

        return count($stale);
    }

    /**
     * Walk the INBOX from newest to oldest, importing at most `$limit` messages
     * that are not stored yet. The returned `remote_uids` is the complete server
     * list, so deletions propagate even on an incremental run.
     *
     * @return array{messages: array<int, array{remote_uid: ?string, raw: string}>, remote_uids: ?array<int, string>}
     */
    private function fetchFromImap(MailAccount $account, int $limit): array
    {
        $client = $this->imapClient($account);

        try {
            $client->connect();
            $client->selectInbox();

            $uids = array_values(array_map('strval', $client->searchAll()));
            // Identifiers stored in any folder: a message parked in the local
            // trash must not be downloaded again.
            $known = $this->knownUids($account, 'remote_uid');

            $messages = [];
            foreach (array_reverse($uids) as $uid) {
                if (count($messages) >= $limit) {
                    break;
                }

                if (isset($known[$uid])) {
                    continue;
                }

                $raw = $client->fetchRaw($uid);
                if ($raw !== null) {
                    $messages[] = ['remote_uid' => $uid, 'raw' => $raw];
                }
            }

            return ['messages' => $messages, 'remote_uids' => $uids];
        } finally {
            $client->close();
        }
    }

    /**
     * @return array{messages: array<int, array{remote_uid: ?string, raw: string}>, remote_uids: null}
     */
    private function fetchFromPop(MailAccount $account, int $limit): array
    {
        $client = $this->popClient($account);

        try {
            $client->connect();

            $list = array_slice($client->list(), -$limit);
            $known = $this->knownUids($account);
            $headers = $known !== [];

            $messages = [];
            foreach ($list as $item) {
                if ($headers) {
                    try {
                        $messageId = $this->headerMessageId(implode("\n", $client->top($item['index'])));
                        if ($messageId !== null && isset($known[$messageId])) {
                            continue;
                        }
                    } catch (Throwable) {
                        // Server without TOP support: fall back to full downloads.
                        $headers = false;
                    }
                }

                // POP3 message numbers are session-scoped, so they are not
                // stored; de-duplication relies on the RFC Message-ID.
                $messages[] = ['remote_uid' => null, 'raw' => $client->retrieve($item['index'])];
            }

            return ['messages' => $messages, 'remote_uids' => null];
        } finally {
            $client->close();
        }
    }

    /** Client seam so the transport can be faked in tests. */
    protected function imapClient(MailAccount $account): ImapClient
    {
        return new ImapClient(
            (string) $account->imap_host,
            (int) ($account->imap_port ?: 993),
            (string) ($account->imap_encryption ?: 'ssl'),
            (string) ($account->imap_username ?: $account->email),
            (string) $account->imap_password,
        );
    }

    /** Client seam so the transport can be faked in tests. */
    protected function popClient(MailAccount $account): Pop3Client
    {
        return new Pop3Client(
            (string) $account->pop_host,
            (int) ($account->pop_port ?: 995),
            (string) ($account->pop_encryption ?: 'ssl'),
            (string) ($account->pop_username ?: $account->email),
            (string) $account->pop_password,
        );
    }

    /**
     * Identifiers already stored for this mailbox.
     *
     * @return array<string, true>
     */
    private function knownUids(MailAccount $account, string $column = 'uid'): array
    {
        $known = [];

        MailMessage::query()
            ->where('mail_account_id', $account->id)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->select($column)
            ->chunk(1000, function ($rows) use ($column, &$known): void {
                foreach ($rows as $row) {
                    $known[(string) $row->getAttribute($column)] = true;
                }
            });

        return $known;
    }

    /** Message-ID from a headers-only block (POP3 TOP), normalised like the parser. */
    private function headerMessageId(string $headers): ?string
    {
        if (! preg_match('/^message-id:\s*(.+)$/im', $headers, $m)) {
            return null;
        }

        $value = trim($m[1], " \t<>");

        return $value === '' ? null : $value;
    }

    private function storeRaw(MailAccount $account, string $raw, ?string $remoteUid = null): bool
    {
        $parsed = $this->parser->parse($raw);
        $uid = ($parsed['message_id'] ?? null) ?: 'sha1:' . sha1($raw);

        return $this->storeParsed($account, $parsed, $remoteUid, $uid) !== null;
    }

    /**
     * Keep a value inside its column: servers send headers that are longer than
     * any sane limit, and one such letter must not break the whole sync.
     */
    private function clip(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit) : $value;
    }

    /**
     * Public testable seam: create one message from already-parsed data.
     * Returns null when the message is a duplicate.
     *
     * @param  array<string, mixed>  $parsed
     */
    public function storeParsed(MailAccount $account, array $parsed, ?string $remoteUid = null, ?string $uidOverride = null): ?MailMessage
    {
        $messageId = $parsed['message_id'] ?? null;
        $uid = $uidOverride ?? ($messageId ?: 'sha1:' . sha1((string) json_encode($parsed)));

        // De-duplicate across all folders so a message moved to trash (or a
        // locally deleted one that is still on the server) is not re-imported.
        if (MailMessage::where('mail_account_id', $account->id)
            ->where('uid', $uid)
            ->exists()) {
            return null;
        }

        $text = $parsed['text'] ?? null;
        $html = $parsed['html'] ?? null;
        $previewSource = $text ?? ($html !== null ? trim(strip_tags($html)) : '');

        $message = MailMessage::create([
            'mail_account_id' => $account->id,
            'user_id' => $account->user_id,
            'folder' => MailMessage::FOLDER_INBOX,
            'uid' => $this->clip($uid, self::HEADER_LIMIT),
            'remote_uid' => $remoteUid,
            'message_id' => $this->clip($messageId, self::HEADER_LIMIT),
            'in_reply_to' => $this->clip($parsed['in_reply_to'] ?? null, self::HEADER_LIMIT),
            'thread_key' => $this->threads->keyForIncoming(
                (int) $account->user_id,
                $parsed['in_reply_to'] ?? null,
                $parsed['references'] ?? null,
                $messageId,
                $parsed['subject'] ?? null,
            ),
            'from_email' => $this->clip($parsed['from']['email'] ?? null, self::HEADER_LIMIT),
            'from_name' => $this->clip($parsed['from']['name'] ?? null, self::HEADER_LIMIT),
            'to_recipients' => $parsed['to'] ?? [],
            'cc_recipients' => $parsed['cc'] ?? [],
            'subject' => $this->clip($parsed['subject'] ?? null, self::SUBJECT_LIMIT),
            'preview' => Str::limit($previewSource, 200),
            'body_text' => $text,
            'body_html' => $html,
            'has_attachments' => !empty($parsed['attachments']),
            'source' => $account->incoming_protocol,
            'received_at' => $this->parseDate($parsed['date'] ?? null) ?? now(),
        ]);

        foreach ((array) ($parsed['attachments'] ?? []) as $attachment) {
            $this->storeAttachment($account, $message, $attachment);
        }

        $this->rules->applyToMessage($message);

        $this->announce($message);

        return $message;
    }

    /**
     * Nudge the user's open mailbox over Reverb, throttled so a batch of synced
     * messages produces a single broadcast per user within the window.
     */
    private function announce(MailMessage $message): void
    {
        $window = (int) config('mail.realtime_throttle_seconds', 5);

        if ($window > 0 && ! Cache::add('mail:realtime:' . $message->user_id, true, $window)) {
            return;
        }

        MailMessageCreated::dispatch(
            (int) $message->user_id,
            (int) $message->mail_account_id,
            (int) $message->id,
            (string) $message->folder,
        );
    }

    /**
     * @param  array{filename: string, mime: ?string, content: string, size: int}  $attachment
     */
    private function storeAttachment(MailAccount $account, MailMessage $message, array $attachment): void
    {
        $path = 'mail/' . $account->id . '/' . Str::uuid() . '-' . $this->safeName($attachment['filename']);

        try {
            Storage::disk('local')->put($path, $attachment['content']);
        } catch (\Throwable) {
            return;
        }

        MailAttachment::create([
            'mail_message_id' => $message->id,
            'filename' => $attachment['filename'],
            'mime_type' => $attachment['mime'],
            'size' => $attachment['size'],
            'path' => $path,
        ]);
    }

    private function safeName(string $name): string
    {
        $name = basename($name);
        $name = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $name) ?? $name;

        return $name !== '' ? Str::limit($name, 120, '') : 'attachment';
    }

    private function parseDate(?string $date): ?\DateTimeInterface
    {
        if ($date === null || trim($date) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($date);
        } catch (\Throwable) {
            return null;
        }
    }
}
