<?php

namespace Database\Seeders;

use App\Models\File;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Ships the user documentation: the space «Руководства» with one article per
 * product section (see database/presets/guides/articles.php).
 *
 * Screenshots live in database/presets/guides/img and are uploaded to the
 * `public` disk once, so articles reference them by file id — the same way an
 * image pasted into the editor is stored. The auth token is appended to
 * `/api/v1/files/{id}` by the SPA, so a seeded page works for every user.
 *
 * The seeder is idempotent: re-running it updates the articles and reuses the
 * uploaded files.
 */
class GuidesSpaceSeeder extends Seeder
{
    private const SPACE_KEY = 'GUIDES';

    private const IMAGE_MARKER = '/\{\{img:([a-z0-9._-]+)\|([^}]*)\}\}/i';

    public function run(): void
    {
        $author = $this->author();

        if ($author === null) {
            $this->command?->warn('No user yet; skipping the «Руководства» documentation preset.');

            return;
        }

        $space = Space::updateOrCreate(
            ['key' => self::SPACE_KEY],
            [
                'created_by' => $author->id,
                'name' => 'Руководства',
                'description' => 'Инструкции для пользователей: по одной статье на каждый раздел продукта.',
                'type' => 'knowledge',
                'visibility' => 'team',
            ],
        );

        $position = 0;

        foreach ($this->articles() as $article) {
            $position++;

            Page::updateOrCreate(
                ['space_id' => $space->id, 'title' => $article['title']],
                [
                    'parent_id' => null,
                    'position' => $position,
                    'author_id' => $author->id,
                    'last_edited_by' => $author->id,
                    'body' => $this->render($article['body'], $author),
                    'status' => 'published',
                    'version' => 1,
                    'labels' => $article['labels'],
                    'metadata' => ['preset' => 'guides'],
                ],
            );
        }

        $this->command?->info(sprintf(
            '«Руководства» preset ready: %d articles in space %s.',
            $position,
            self::SPACE_KEY,
        ));
    }

    /** The documentation is authored by the first administrator (or the first user). */
    private function author(): ?User
    {
        return User::query()
            ->whereHas('role', fn ($query) => $query->where('name', 'admin'))
            ->orderBy('id')
            ->first()
            ?? User::query()->orderBy('id')->first();
    }

    /**
     * @return array<int, array{title: string, labels: list<string>, body: string}>
     */
    private function articles(): array
    {
        /** @var array<int, array{title: string, labels: list<string>, body: string}> $articles */
        $articles = require database_path('presets/guides/articles.php');

        return $articles;
    }

    /**
     * Replace every `{{img:file|caption}}` marker with the uploaded image.
     */
    private function render(string $body, User $author): string
    {
        return (string) preg_replace_callback(
            self::IMAGE_MARKER,
            function (array $matches) use ($author): string {
                $url = $this->uploadImage($matches[1], $author);
                $caption = trim($matches[2]);

                if ($caption === '') {
                    return '<p><img src="' . $url . '" alt="Скриншот раздела"></p>';
                }

                return '<figure><img src="' . $url . '" alt="' . e($caption) . '">'
                    . '<figcaption>' . e($caption) . '</figcaption></figure>';
            },
            $body,
        );
    }

    /** Upload a preset screenshot once and return its API url. */
    private function uploadImage(string $name, User $author): string
    {
        $source = database_path('presets/guides/img/' . $name);

        if (! is_file($source)) {
            throw new RuntimeException('Preset screenshot is missing: ' . $source);
        }

        $storedName = 'files/guides/' . $name;

        // Always refresh the bytes: the preset ships the current screenshots and
        // a re-seed must not keep an older copy of them.
        Storage::disk('public')->put($storedName, (string) file_get_contents($source));

        $file = File::updateOrCreate(
            ['stored_name' => $storedName],
            [
                'uploaded_by' => $author->id,
                'original_name' => $name,
                'mime_type' => 'image/png',
                'size' => (int) filesize($source),
                'disk' => 'public',
                'path' => $storedName,
            ],
        );

        return '/api/v1/files/' . $file->id;
    }
}
