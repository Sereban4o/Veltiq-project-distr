<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A real letter from a counterparty had a 259-character subject ("= ?utf-8?B?…"
 * words stacked), and `varchar(255)` rejected the whole sync with
 * `SQLSTATE[22001] value too long`. RFC 5322 allows a 998-byte header line, and
 * display names / Message-IDs can be longer than 255 bytes as well, so the
 * header columns get room for what servers actually send.
 */
return new class() extends Migration {
    public function up(): void
    {
        Schema::table('mail_messages', function (Blueprint $table) {
            $table->string('subject', 998)->nullable()->change();
            $table->string('from_email', 512)->nullable()->change();
            $table->string('from_name', 512)->nullable()->change();
            $table->string('message_id', 512)->nullable()->change();
            $table->string('in_reply_to', 512)->nullable()->change();
            $table->string('uid', 512)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('mail_messages', function (Blueprint $table) {
            $table->string('subject')->nullable()->change();
            $table->string('from_email')->nullable()->change();
            $table->string('from_name')->nullable()->change();
            $table->string('message_id')->nullable()->change();
            $table->string('in_reply_to')->nullable()->change();
            $table->string('uid')->nullable()->change();
        });
    }
};
