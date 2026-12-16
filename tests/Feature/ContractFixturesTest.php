<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Comments\Events\CommentApproved;
use RoundlyConsulting\Comments\Events\CommentCreated;
use RoundlyConsulting\Comments\Events\CommentDeleted;
use RoundlyConsulting\Comments\Events\CommentHidden;
use RoundlyConsulting\Comments\Events\CommentMentioned;
use RoundlyConsulting\Comments\Events\CommentsTransferred;
use RoundlyConsulting\Comments\Events\CommentThreadLocked;
use RoundlyConsulting\Comments\Events\CommentThreadUnlocked;
use RoundlyConsulting\Comments\Events\CommentUpdated;
use RoundlyConsulting\Comments\Exceptions\CommentRejectedException;
use RoundlyConsulting\Comments\Exceptions\CommentsLockedException;
use RoundlyConsulting\Comments\Exceptions\InvalidCommentBodyException;
use RoundlyConsulting\Comments\Exceptions\InvalidCommentMetaPathException;
use RoundlyConsulting\Comments\Exceptions\InvalidCommentParentException;
use RoundlyConsulting\Comments\Exceptions\InvalidCommentTransferException;
use RoundlyConsulting\Comments\Exceptions\MaxReplyDepthExceededException;
use RoundlyConsulting\Comments\Exceptions\UnauthorizedCommentActionException;
use RoundlyConsulting\Comments\Facades\Comments;
use RoundlyConsulting\Comments\Http\Resources\CommentResource;
use RoundlyConsulting\Comments\Models\Comment;
use RoundlyConsulting\Comments\Models\CommentMention;
use RoundlyConsulting\Comments\Support\Blocklist;
use RoundlyConsulting\Comments\Support\CommentBodyMediaRenderer;
use RoundlyConsulting\Comments\Support\CommentMetaPath;
use RoundlyConsulting\Comments\Tests\ActorTestModel;
use RoundlyConsulting\Comments\Tests\Fixtures\MentionGroupFixture;
use RoundlyConsulting\Comments\Tests\PostTestModel;
use RoundlyConsulting\Likes\Facades\Likes;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (comments-for-rust-laravel) copies byte-identical: the
 * comments tables' SQLite schema; the text rules (blocklist matches, mention handles, inline media
 * tokens, meta paths) and every message in en + sk; and a fixed scenario's rows, events, threaded
 * JSON resource, orderings, counts and moderation flows. Comment and actor ids are relative to the
 * scenario's first comment and actor (1-based); host types are class basenames, which the Rust
 * twin's fixture models use as their morph names. Run with COMMENTS_WRITE_CONTRACT=1 to rewrite
 * them. Only bigint keys on SQLite produce them.
 */

function commentsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('COMMENTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function commentsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** The message of the exception `$call` throws. */
function commentsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('comments.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

afterEach(function (): void {
    Carbon::setTestNow();
    App::setLocale('en');
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['comments', 'comment_mentions', 'comment_locks', 'comment_revisions', 'comment_mention_notifications'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    commentsContract('schema.sqlite.json', commentsContractJson($tables));
});

it('matches the text contract fixture', function (): void {
    config()->set('comments.blocklist', ['spam', 'f*ck', '/f+ree/i', '/^start/m', 'Ölfass', 'a.b', '/unclosed(']);

    $bodies = [
        'This is SPAM!',
        'spammer here',
        'Free stuff',
        'ffffree',
        'go f*ck yourself',
        'Ölfass voll',
        'das ölfass',
        'aXb',
        'a.b c',
        "start\nend",
        "line\nstart",
        "line\nrestart",
        'café spam',
        '/unclosed( it',
        'nothing to see',
    ];

    $blocklist = app(Blocklist::class);
    $matches = [];

    foreach ($bodies as $body) {
        $matches[] = ['body' => $body, 'matches' => $blocklist->matches($body)];
    }

    $held = [];

    foreach (['pending', 'hidden', 'reject'] as $action) {
        config()->set('comments.blocklist_action', $action);

        $held[$action] = [
            'clean' => $blocklist->heldStatus('all good')?->value,
            'blocked' => $action === 'reject'
                ? commentsContractError(static fn (): mixed => $blocklist->heldStatus('so much spam'))
                : $blocklist->heldStatus('so much spam')?->value,
        ];
    }

    config()->set('comments.blocklist', []);

    // The mention parser, through a real write: the stored handles, in order.
    $mentionBodies = [
        'hi @alice.',
        '@bob-smith, @c_d and @e.f',
        'mail me at a@b.com',
        '@@x',
        '@a.b.c... done',
        '(@paren) [@bracket]',
        '@-bad @_ok @.dot',
        '@über @x',
        'dup @a @a @A',
        "@john.doe's turn",
        'trailing @',
        'tab	@tab',
        '@9lives @x-',
    ];

    $post = PostTestModel::create();
    $mentions = [];

    foreach ($mentionBodies as $body) {
        $comment = Comments::on($post)->body($body)->post();
        $mentions[] = [
            'body' => $body,
            'handles' => $comment->mentions()->orderBy('id')->pluck('handle')->all(),
        ];
    }

    // Inline tokens of a comment without attachments: every token resolves to nothing.
    $uuid = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    $tokenBody = "See [media:{$uuid}] and [media:{$uuid}|thumb], not [media:123] nor [media:{$uuid}|bad variant].";
    $renderer = app(CommentBodyMediaRenderer::class);
    $tokenComment = Comments::on($post)->body($tokenBody)->post();

    $rendering = ['uuids' => $renderer->extractUuids($tokenBody)];

    foreach (['strip', 'keep'] as $onMissing) {
        config()->set('comments.media.inline.on_missing', $onMissing);
        $rendering[$onMissing] = $tokenComment->renderBody()->toHtml();
    }

    config()->set('comments.media.inline.enabled', false);
    $rendering['disabled'] = $tokenComment->renderBody()->toHtml();

    $paths = [];

    foreach (['tickets.role', 'a', 'a_1.b2', 'Tickets.role', 'a..b', '.a', 'a.', 'a.0', '0', 'a-b', 'a.b c', ''] as $path) {
        try {
            $paths[] = ['path' => $path, 'column' => CommentMetaPath::column($path)];
        } catch (InvalidCommentMetaPathException) {
            $paths[] = ['path' => $path, 'column' => null];
        }
    }

    $messages = [];

    foreach (['en', 'sk'] as $locale) {
        App::setLocale($locale);

        $messages[$locale] = [
            'body_empty' => InvalidCommentBodyException::empty()->getMessage(),
            'body_too_long' => InvalidCommentBodyException::tooLong(5000)->getMessage(),
            'max_depth_exceeded' => MaxReplyDepthExceededException::make(5)->getMessage(),
            'rejected' => CommentRejectedException::blocked()->getMessage(),
            'locked' => CommentsLockedException::make()->getMessage(),
            'foreign_parent' => InvalidCommentParentException::foreignSubject()->getMessage(),
            'unauthorized' => UnauthorizedCommentActionException::make()->getMessage(),
            'invalid_meta_path' => InvalidCommentMetaPathException::make('Tickets.role')->getMessage(),
            'transfer_same_subject' => InvalidCommentTransferException::sameSubject()->getMessage(),
        ];
    }

    commentsContract('text.json', commentsContractJson([
        'blocklist' => $matches,
        'held' => $held,
        'mentions' => $mentions,
        'rendering' => $rendering,
        'meta_paths' => $paths,
        'messages' => $messages,
    ]));
});

it('matches the wire contract fixture', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-01-01 00:00:00'));
    $tick = static function (): void {
        Carbon::setTestNow(Carbon::now()->addSecond());
    };

    $ada = ActorTestModel::create();
    $bob = ActorTestModel::create();
    $cy = ActorTestModel::create();
    $postOne = PostTestModel::create();
    $postTwo = PostTestModel::create();

    $firstComment = null;
    // The first comment written anchors every relative id; the first CommentCreated sets it.
    $commentId = static function (Comment|int|null $comment) use (&$firstComment): ?int {
        $key = $comment instanceof Comment ? $comment->getKey() : $comment;

        if ($key === null) {
            return null;
        }

        $firstComment ??= (int) $key;

        return (int) $key - $firstComment + 1;
    };
    $host = static function (?string $type, mixed $id) use ($ada, $postOne): ?array {
        if ($type === null) {
            return null;
        }

        $first = $type === ActorTestModel::class ? $ada->getKey() : $postOne->getKey();

        return ['type' => class_basename($type), 'id' => (int) $id - (int) $first + 1];
    };
    $model = static fn (Model $model): ?array => $host($model->getMorphClass(), $model->getKey());

    $events = [];
    $record = static function (string $name, array $fields) use (&$events): void {
        $events[] = ['event' => $name, ...$fields];
    };
    foreach ([
        CommentCreated::class => 'CommentCreated',
        CommentUpdated::class => 'CommentUpdated',
        CommentApproved::class => 'CommentApproved',
        CommentHidden::class => 'CommentHidden',
        CommentDeleted::class => 'CommentDeleted',
        CommentThreadLocked::class => 'CommentThreadLocked',
        CommentThreadUnlocked::class => 'CommentThreadUnlocked',
    ] as $class => $name) {
        Event::listen($class, static function (object $event) use ($record, $name, $commentId): void {
            /** @var Comment $comment */
            $comment = $event->comment;
            $record($name, ['comment' => $commentId($comment), 'status' => $comment->status->value]);
        });
    }
    Event::listen(CommentMentioned::class, static function (CommentMentioned $event) use ($record, $commentId, $host): void {
        $record('CommentMentioned', [
            'comment' => $commentId($event->mention->comment_id),
            'handle' => $event->mention->handle,
            'mentionable' => $host($event->mention->mentionable_type, $event->mention->mentionable_id),
        ]);
    });
    Event::listen(CommentsTransferred::class, static function (CommentsTransferred $event) use ($record, $model): void {
        $record('CommentsTransferred', ['from' => $model($event->from), 'to' => $model($event->to), 'count' => $event->count]);
    });

    $team = new MentionGroupFixture([$ada, $bob, $cy, $bob]);
    $people = ['ada' => $ada, 'bob' => $bob, 'cy' => $cy];
    config()->set('comments.mention_resolver', static fn (string $handle): MentionGroupFixture|ActorTestModel|null => $handle === 'team' ? $team : ($people[$handle] ?? null));
    config()->set('comments.edit_history', true);
    config()->set('comments.blocklist', ['spam', '/f+ree/i']);
    config()->set('comments.blocklist_action', 'pending');

    $mentionRows = static fn (): array => CommentMention::query()->orderBy('id')->get()->map(static fn (CommentMention $mention): array => [
        'comment' => $commentId($mention->comment_id),
        'handle' => $mention->handle,
        'mentionable' => $host($mention->mentionable_type, $mention->mentionable_id),
        'notified' => $mention->notified_at !== null,
    ])->all();

    $errors = [];

    // A thread on post one: a root mentioning a person twice (directly and through a group), a
    // reply and a grand-reply.
    $root = Comments::on($postOne)->as($ada)->body('  Hello @bob and @nobody, meet @team.  ')->post();
    $tick();
    $reply = Comments::on($postOne)->as($bob)->body('Thanks @ada.')->reply($root)->post();
    $tick();
    $grandReply = Comments::on($postOne)->as($cy)->body('Agreed!')->reply($reply)->post();
    $tick();
    $private = Comments::on($postOne)->as($ada)->body('Private note')->visible(false)->post();
    $tick();
    $meta = Comments::on($postOne)->as($cy)->body('With meta')->meta(['tickets' => ['role' => 'agent']])->meta(['tickets' => ['role' => 'agent', 'n' => 5, 'flag' => true], 'x' => null])->post();
    $tick();

    // Held for approval, its mention waiting until a moderator approves it.
    config()->set('comments.require_approval', true);
    $held = Comments::on($postOne)->as($bob)->body('Needs review @cy')->post();
    config()->set('comments.require_approval', false);
    $tick();
    Comments::approve($held);
    $tick();
    $mentionsBeforeEdits = $mentionRows();

    // The blocklist holds a write (pending) or hides it.
    $free = Comments::on($postOne)->as($cy)->body('Get FREE stuff')->post();
    $tick();
    config()->set('comments.blocklist_action', 'hidden');
    $spam = Comments::on($postTwo)->as($cy)->body('this is spam')->post();
    $tick();
    config()->set('comments.blocklist_action', 'reject');
    $errors['rejected'] = commentsContractError(static fn (): Comment => Comments::on($postOne)->as($cy)->body('more spam')->post());
    $blocklisted = ['so much spam' => Comments::blocklisted('  so much spam '), 'clean' => Comments::blocklisted('clean')];
    config()->set('comments.blocklist_action', 'pending');

    // Edits: each keeps the body it replaced; a blocklisted edit tightens approved → pending.
    Comments::update($root, 'Hello again @bob', $ada);
    $tick();
    Comments::update($root, 'Hello once more @cy', $bob);
    $tick();
    Comments::update($root, 'Hello once more @cy', $bob);
    $tick();
    Comments::update($reply, 'Thanks, free stuff', null);
    $tick();
    Comments::approve($reply);
    $tick();
    Comments::hide($free);
    $tick();

    // Locks.
    Comments::lockThread($reply);
    $tick();
    Comments::lockThread($reply);
    $errors['reply_in_locked_thread'] = commentsContractError(static fn (): Comment => Comments::on($postOne)->as($ada)->body('No')->reply($grandReply)->post());
    $errors['edit_in_locked_thread'] = commentsContractError(static fn (): Comment => Comments::update($grandReply, 'No'));
    $threadLocked = [
        'root' => Comments::isThreadLocked($root),
        'reply' => Comments::isThreadLocked($reply),
        'grand_reply' => Comments::isThreadLocked($grandReply),
    ];
    Comments::unlockThread($reply);
    $tick();
    Comments::unlockThread($reply);
    Comments::lock($postTwo);
    Comments::lock($postTwo);
    $subjectLocked = ['one' => Comments::isLocked($postOne), 'two' => Comments::isLocked($postTwo)];
    $errors['write_on_locked_subject'] = commentsContractError(static fn (): Comment => Comments::on($postTwo)->as($ada)->body('No')->post());
    Comments::unlock($postTwo);

    // Validation.
    $errors['empty'] = commentsContractError(static fn (): Comment => Comments::on($postOne)->body(" \n\t ")->post());
    config()->set('comments.max_length', 10);
    $errors['too_long'] = commentsContractError(static fn (): Comment => Comments::on($postOne)->body('eleven chars')->post());
    $tenMultibyte = Comments::on($postTwo)->as($ada)->body('ščťžýáíéúô')->post();
    config()->set('comments.max_length', 5000);
    $tick();
    config()->set('comments.max_depth', 3);
    $errors['too_deep'] = commentsContractError(static fn (): Comment => Comments::on($postOne)->body('Too deep')->reply($grandReply)->post());
    config()->set('comments.max_depth', 5);
    $errors['foreign_parent'] = commentsContractError(static fn (): Comment => Comments::on($postTwo)->body('Wrong')->reply($root)->post());
    $errors['same_subject'] = commentsContractError(static fn (): int => Comments::transfer($postOne, $postOne));
    $errors['meta_path'] = commentsContractError(static fn (): mixed => Comments::for($postOne)->whereMeta('a.0', 'x'));

    // Soft delete, then the threaded resource in both deleted-comment modes.
    $likes = Likes::actor($bob)->like($root);
    Likes::actor($cy)->like($root);
    Comments::delete($grandReply);
    $tick();
    Comments::delete($private);
    $tick();
    Comments::restore($private);
    $tick();

    $render = static function (Collection $comments): array {
        $load = static function (Collection $comments) use (&$load): void {
            $comments->load(['actor', 'revisions.editor', 'likes']);
            foreach ($comments as $comment) {
                if ($comment->relationLoaded('replies')) {
                    $load($comment->replies);
                }
            }
        };
        $load($comments);

        return CommentResource::collection($comments)->response()->getData(true)['data'];
    };
    $actorId = static fn (int $id): int => $id - (int) $ada->getKey() + 1;
    $relative = static function (array $nodes) use (&$relative, $commentId, $actorId): array {
        return array_map(static function (array $node) use (&$relative, $commentId, $actorId): array {
            $node['id'] = $commentId($node['id']);
            $node['parent_id'] = $commentId($node['parent_id']);
            if (is_array($node['author'] ?? null)) {
                $node['author']['id'] = $actorId($node['author']['id']);
            }
            foreach ($node['history'] ?? [] as $at => $revision) {
                if (is_array($revision['editor'] ?? null)) {
                    $node['history'][$at]['editor']['id'] = $actorId($revision['editor']['id']);
                }
            }
            if (isset($node['replies'])) {
                $node['replies'] = $relative($node['replies']);
            }

            return $node;
        }, $nodes);
    };

    $threads = ['remove' => $relative($render($postOne->threadedComments()->get()))];
    config()->set('comments.deleted_comments', 'placeholder');
    $threads['placeholder'] = $relative($render($postOne->threadedComments()->get()));
    config()->set('comments.deleted_comments', 'remove');

    $ids = static fn (iterable $comments): array => array_values(array_map($commentId, [...$comments]));
    $tree = static function (iterable $comments) use (&$tree, $commentId): array {
        $nodes = [];
        foreach ($comments as $comment) {
            $nodes[] = [
                'id' => $commentId($comment),
                'replies' => $comment->relationLoaded('replies') ? $tree($comment->replies) : null,
            ];
        }

        return $nodes;
    };

    config()->set('comments.order', 'latest');
    $latest = $ids($postOne->approvedComments()->get());
    config()->set('comments.order', 'oldest');
    $oldest = $ids($postOne->approvedComments()->get());
    config()->set('comments.order', 'latest');

    $queries = [
        'latest' => $latest,
        'oldest' => $oldest,
        'for_one' => $ids(Comments::for($postOne)->oldest()->get()),
        'pending' => $ids(Comments::for($postOne)->pending()->get()),
        'hidden' => $ids(Comments::query()->hidden()->oldest()->get()),
        'visible' => $ids(Comments::for($postOne)->visible()->oldest()->get()),
        'by_cy' => $ids(Comments::byAuthor($cy)->newest()->get()),
        'roots_with_deleted' => $ids(Comments::for($postOne)->rootsOnly()->withDeleted()->oldest()->get()),
        'meta_role' => $ids(Comments::query()->whereMeta('tickets.role', 'agent')->get()),
        'meta_number' => $ids(Comments::query()->whereMeta('tickets.n', 5)->get()),
        'meta_flag' => $ids(Comments::query()->whereMeta('tickets.flag', true)->get()),
        'meta_missing' => $ids(Comments::for($postOne)->whereMetaMissing('tickets.role')->oldest()->get()),
        'meta_null_present' => $ids(Comments::for($postOne)->whereMetaMissing('x')->oldest()->get()),
        'most_liked' => $ids(Comments::for($postOne)->rootsOnly()->orderByLikesDesc()->oldest()->get()),
        'moderation_tree' => $tree(Comments::for($postOne)->rootsOnly()->withReplies()->oldest()->get()),
        'public_tree' => $tree(Comments::for($postOne)->rootsOnly()->withReplies()->visible()->oldest()->get()),
        'deleted_tree' => $tree(Comments::for($postOne)->rootsOnly()->withDeleted()->withReplies()->oldest()->get()),
        'count_for_one' => Comments::for($postOne)->count(),
    ];

    $postOne->loadCommentCount();
    $postTwo->loadCommentCount();
    $counts = [
        'one' => $postOne->comments_count,
        'two' => $postTwo->comments_count,
        'with_counts' => PostTestModel::query()->withCommentCounts()->orderBy('id')->pluck('comments_count')->all(),
    ];

    $comment = Comment::withTrashed()->findOrFail($root->getKey());
    $models = [
        'is_placeholder' => $grandReply->fresh()?->isPlaceholder(),
        'meta' => Comment::query()->findOrFail($meta->getKey())->meta(),
        'meta_value' => Comment::query()->findOrFail($meta->getKey())->meta('tickets.role'),
        'meta_default' => Comment::query()->findOrFail($meta->getKey())->meta('tickets.missing', 'none'),
        'has_meta_null' => Comment::query()->findOrFail($meta->getKey())->hasMeta('x'),
        'has_meta_missing' => Comment::query()->findOrFail($meta->getKey())->hasMeta('y'),
        'history' => Comments::history($comment)->map(static fn ($revision): array => [
            'revision' => $revision->revision,
            'body' => $revision->body,
            'editor' => $revision->editor_type === null ? null : $host($revision->editor_type, $revision->editor_id),
        ])->all(),
        'multibyte' => $tenMultibyte->comment,
    ];

    // Bulk moderation, then a transfer of everything on post one.
    $tick();
    $approvedAll = Comments::for($postOne)->pending()->approveAll();
    $tick();
    $hiddenAll = Comments::for($postTwo)->hideAll();
    $tick();
    $moved = Comments::transfer($postOne, $postTwo);
    $afterTransfer = [
        'approved_all' => $approvedAll,
        'hidden_all' => $hiddenAll,
        'moved' => $moved,
        'moved_again' => Comments::transfer($postOne, $postTwo),
        'two_count' => Comments::for($postTwo)->count(),
        'two_with_deleted' => Comments::for($postTwo)->withDeleted()->count(),
    ];

    $rows = Comment::withTrashed()->orderBy('id')->get()->map(static fn (Comment $comment): array => [
        'id' => $commentId($comment),
        'visible' => $comment->visible,
        'status' => $comment->status->value,
        'parent_id' => $commentId($comment->parent_id),
        'actor' => $host($comment->actor_type, $comment->actor_id),
        'commentable' => $host($comment->commentable_type, $comment->commentable_id),
        'comment' => $comment->comment,
        'locked' => $comment->locked_at !== null,
        'meta' => $comment->meta,
        'created_at' => $comment->created_at?->toIso8601String(),
        'updated_at' => $comment->updated_at?->toIso8601String(),
        'deleted' => $comment->deleted_at !== null,
    ])->all();

    expect($likes)->toBeTrue();

    commentsContract('wire.json', commentsContractJson([
        'errors' => $errors,
        'blocklisted' => $blocklisted,
        'locks' => ['thread' => $threadLocked, 'subject' => $subjectLocked],
        'threads' => $threads,
        'queries' => $queries,
        'counts' => $counts,
        'models' => $models,
        'after_transfer' => $afterTransfer,
        'rows' => $rows,
        'mentions' => ['before_edits' => $mentionsBeforeEdits, 'after' => $mentionRows()],
        'events' => $events,
    ]));
});
