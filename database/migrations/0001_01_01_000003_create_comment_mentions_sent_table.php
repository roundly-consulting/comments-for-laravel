<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/**
 * 2.2.0 — who a comment has notified. Additive: a new table, nothing in the shipped tables
 * changes. One row per person a comment's mentions notified, kept when an edit drops the mention,
 * so removing a mention and adding it back never notifies that person again. The unique index is
 * the claim: the insert that wins it is the one that fires `CommentMentioned`.
 *
 * Mentions notified before this table existed are copied in, so an upgrade re-notifies no one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $keyType = KeyType::fromConfig('comments.key_type');

        Schema::create('comment_mentions_sent', function (Blueprint $table) use ($keyType): void {
            $table->id();
            $table->foreignId('comment_id');
            $table->morphKey('mentionable', $keyType, nullable: false);
            $table->timestamp('notified_at');

            $table->unique(['comment_id', 'mentionable_type', 'mentionable_id'], 'comment_mentions_sent_unique');
        });

        DB::table('comment_mentions_sent')->insertUsing(
            ['comment_id', 'mentionable_type', 'mentionable_id', 'notified_at'],
            static fn (Builder $query): Builder => $query
                ->from('comment_mentions')
                ->select(['comment_id', 'mentionable_type', 'mentionable_id'])
                ->selectRaw('min(notified_at)')
                ->whereNotNull('notified_at')
                ->whereNotNull('mentionable_type')
                ->whereNotNull('mentionable_id')
                ->groupBy(['comment_id', 'mentionable_type', 'mentionable_id']),
        );
    }
};
