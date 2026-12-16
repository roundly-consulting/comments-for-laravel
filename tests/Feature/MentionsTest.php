<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Comments\Enums\CommentStatus;
use RoundlyConsulting\Comments\Events\CommentMentioned;
use RoundlyConsulting\Comments\Facades\Comments;
use RoundlyConsulting\Comments\Models\CommentMention;
use RoundlyConsulting\Comments\Tests\ActorTestModel;
use RoundlyConsulting\Comments\Tests\MentionResolverTestFixture;
use RoundlyConsulting\Comments\Tests\PostTestModel;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;

it('parses and stores @handles even without a resolver', function (): void {
    $post = PostTestModel::create();

    $comment = Comments::on($post)->body('hey @alice and @bob_99')->post();

    expect($comment->mentions()->pluck('handle')->all())->toBe(['alice', 'bob_99']);
});

it('does not mistake an email for a mention', function (): void {
    $post = PostTestModel::create();

    $comment = Comments::on($post)->body('mail me at user@example.com')->post();

    expect($comment->mentions()->count())->toBe(0);
});

it('deduplicates repeated handles', function (): void {
    $post = PostTestModel::create();

    $comment = Comments::on($post)->body('@alice @alice again')->post();

    expect($comment->mentions()->count())->toBe(1);
});

it('resolves handles to models and links them', function (): void {
    $alice = ActorTestModel::create();

    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => $handle === 'alice' ? $alice : null);

    $post = PostTestModel::create();
    $comment = Comments::on($post)->body('hi @alice and @ghost')->post();

    $resolved = $comment->mentions()->where('handle', 'alice')->first();
    $unresolved = $comment->mentions()->where('handle', 'ghost')->first();

    expect($resolved->mentionable->is($alice))->toBeTrue()
        ->and($unresolved->mentionable_id)->toBeNull();
});

it('dispatches CommentMentioned for resolved mentions only', function (): void {
    Event::fake([CommentMentioned::class]);
    $alice = ActorTestModel::create();

    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => $handle === 'alice' ? $alice : null);

    $post = PostTestModel::create();
    Comments::on($post)->body('@alice @ghost')->post();

    Event::assertDispatchedTimes(CommentMentioned::class, 1);
});

it('re-syncs mentions when the comment is edited', function (): void {
    $post = PostTestModel::create();
    $comment = Comments::on($post)->body('@alice')->post();

    Comments::update($comment, 'now mentioning @bob instead');

    expect($comment->mentions()->pluck('handle')->all())->toBe(['bob']);
});

it('notifies only newly mentioned people when a comment is edited', function (): void {
    // Regression: an edit deleted and re-created every mention row and dispatched
    // CommentMentioned for each one, so everyone already mentioned was notified again.
    $alice = ActorTestModel::create();
    $bob = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => match (strtolower($handle)) {
        'alice' => $alice,
        'bob' => $bob,
        default => null,
    });

    $comment = Comments::on(PostTestModel::create())->body('hi @alice')->post();
    $aliceRow = $comment->mentions()->sole();

    Event::fake([CommentMentioned::class]);

    Comments::update($comment, 'hi @alice and @bob');

    Event::assertDispatchedTimes(CommentMentioned::class, 1);
    Event::assertDispatched(CommentMentioned::class, fn (CommentMentioned $event): bool => $event->mention->mentionable?->is($bob) === true);
    expect($comment->mentions()->whereKey($aliceRow->getKey())->exists())->toBeTrue();
});

it('does not re-notify on an edit that keeps the same mentions', function (): void {
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => strtolower($handle) === 'alice' ? $alice : null);

    $comment = Comments::on(PostTestModel::create())->body('hi @alice')->post();

    Event::fake([CommentMentioned::class]);

    Comments::update($comment, 'hello again @alice');
    // Same person under a different handle is not a new mention either.
    Comments::update($comment, 'hello again @Alice');

    Event::assertNotDispatched(CommentMentioned::class);
    expect($comment->mentions()->pluck('handle')->all())->toBe(['Alice']);
});

it('never re-notifies a mention that an edit removed and a later edit re-added', function (): void {
    $alice = ActorTestModel::create();
    $bob = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => match (strtolower($handle)) {
        'alice' => $alice,
        'bob' => $bob,
        default => null,
    });

    $comment = Comments::on(PostTestModel::create())->body('hi @alice')->post();

    Event::fake([CommentMentioned::class]);

    Comments::update($comment, 'hi @bob');
    Comments::update($comment, 'hi @bob and @alice');
    // Under another handle too: the person was notified, not the handle.
    Comments::update($comment, 'hi @bob');
    Comments::update($comment, 'hi @bob and @Alice');

    Event::assertDispatchedTimes(CommentMentioned::class, 1);
    Event::assertDispatched(CommentMentioned::class, fn (CommentMentioned $event): bool => $event->mention->mentionable?->is($bob) === true);
    expect($comment->mentions()->where('handle', 'Alice')->sole()->notified_at)->not->toBeNull();
});

it('never re-notifies a re-added mention once a held edit is approved', function (): void {
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => $handle === 'alice' ? $alice : null);
    config()->set('comments.blocklist', ['spam']);
    config()->set('comments.blocklist_action', 'pending');

    $comment = Comments::on(PostTestModel::create())->body('hi @alice')->post();

    Event::fake([CommentMentioned::class]);

    Comments::update($comment, 'hi there');
    Comments::update($comment, 'spam for @alice');
    expect($comment->fresh()?->status)->toBe(CommentStatus::Pending);
    Comments::approve($comment);

    Event::assertNotDispatched(CommentMentioned::class);
});

it('remembers who a comment notified', function (): void {
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => $handle === 'alice' ? $alice : null);

    $comment = Comments::on(PostTestModel::create())->body('hi @alice and @ghost')->post();
    Comments::update($comment, 'hi');

    expect(DB::table('comment_mention_notifications')->get(['comment_id', 'mentionable_type', 'mentionable_id'])->map(fn (object $row): array => (array) $row)->all())
        ->toEqual([['comment_id' => $comment->getKey(), 'mentionable_type' => $alice->getMorphClass(), 'mentionable_id' => $alice->getKey()]]);
});

it('copies mentions notified before the upgrade, so an upgrade re-notifies no one', function (): void {
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => strtolower($handle) === 'alice' ? $alice : null);

    $comment = Comments::on(PostTestModel::create())->body('hi @alice and @Alice and @ghost')->post();

    // A 2.1 install: the mention rows carry `notified_at`, the table does not exist yet.
    Schema::drop('comment_mention_notifications');
    (require __DIR__.'/../../database/migrations/0001_01_01_000003_create_comment_mention_notifications_table.php')->up();

    expect(DB::table('comment_mention_notifications')->count())->toBe(1);

    Event::fake([CommentMentioned::class]);

    Comments::update($comment, 'hi');
    Comments::update($comment, 'hi @alice');

    Event::assertNotDispatched(CommentMentioned::class);
});

it('resolves a mention at the end of a sentence', function (): void {
    Event::fake([CommentMentioned::class]);
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => $handle === 'alice' ? $alice : null);

    $comment = Comments::on(PostTestModel::create())->body('Great point, thanks @alice.')->post();

    expect($comment->mentions()->pluck('handle')->all())->toBe(['alice']);
    Event::assertDispatchedTimes(CommentMentioned::class, 1);
});

it('keeps dots inside a handle but trims trailing punctuation', function (): void {
    $comment = Comments::on(PostTestModel::create())->body('ping @john.doe, @jane- and @bob_99...')->post();

    expect($comment->mentions()->pluck('handle')->all())->toEqualCanonicalizing(['john.doe', 'jane', 'bob_99']);
});

it('does not notify for a comment the blocklist hid', function (): void {
    Event::fake([CommentMentioned::class]);
    config()->set('comments.blocklist', ['casino']);
    config()->set('comments.blocklist_action', 'hidden');
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => $handle === 'alice' ? $alice : null);

    $comment = Comments::on(PostTestModel::create())->body('@alice casino bonus')->post();

    expect($comment->status)->toBe(CommentStatus::Hidden)
        ->and($comment->mentions()->sole()->mentionable?->is($alice))->toBeTrue();
    Event::assertNotDispatched(CommentMentioned::class);
});

it('notifies a held comment\'s mentions once, when it is approved', function (): void {
    Event::fake([CommentMentioned::class]);
    config()->set('comments.require_approval', true);
    $alice = ActorTestModel::create();
    $bob = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => match ($handle) {
        'alice' => $alice,
        'bob' => $bob,
        default => null,
    });

    $comment = Comments::on(PostTestModel::create())->body('hi @alice')->post();
    Comments::update($comment, 'hi @alice and @bob');

    Event::assertNotDispatched(CommentMentioned::class);

    Comments::approve($comment);

    Event::assertDispatchedTimes(CommentMentioned::class, 2);

    Comments::hide($comment);
    Comments::approve($comment);
    Comments::update($comment, 'hi @alice and @bob again');

    Event::assertDispatchedTimes(CommentMentioned::class, 2);
});

it('does not re-notify someone re-mentioned under another handle after approval', function (): void {
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => strtolower($handle) === 'alice' ? $alice : null);

    $comment = Comments::on(PostTestModel::create())->body('hi @alice')->post();
    Comments::update($comment, 'hi @Alice');

    Event::fake([CommentMentioned::class]);

    Comments::hide($comment);
    Comments::approve($comment);

    Event::assertNotDispatched(CommentMentioned::class);
});

it('notifies nobody when a concurrent approval already claimed the mention', function (): void {
    config()->set('comments.require_approval', true);
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', fn (string $handle): ?ActorTestModel => $handle === 'alice' ? $alice : null);
    $comment = Comments::on(PostTestModel::create())->body('hi @alice')->post();

    Event::fake([CommentMentioned::class]);

    // Another worker stamps the row right after this approval read it.
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced): void {
        if (! $raced && str_contains($query->sql, 'comment_mentions') && str_contains($query->sql, 'is not null')) {
            $raced = true;
            CommentMention::query()->update(['notified_at' => now()]);
        }
    });

    Comments::approve($comment);

    expect($raced)->toBeTrue();
    Event::assertNotDispatched(CommentMentioned::class);
});

it('resolves through a config:cache-safe resolver', function (mixed $resolver): void {
    Event::fake([CommentMentioned::class]);
    $alice = ActorTestModel::create();
    config()->set('comments.mention_resolver', $resolver);

    // config:cache writes the config with var_export, which a closure cannot survive.
    expect(var_export($resolver, true))->toBeString();

    $comment = Comments::on(PostTestModel::create())->body("thanks @user{$alice->getKey()}.")->post();

    expect($comment->mentions()->sole()->mentionable?->is($alice))->toBeTrue();
    Event::assertDispatchedTimes(CommentMentioned::class, 1);
})->with([
    'invokable class' => [MentionResolverTestFixture::class],
    'class and method' => [[MentionResolverTestFixture::class, 'resolve']],
]);

it('refuses a resolver that is not callable instead of resolving no one (strict config)', function (mixed $resolver): void {
    config()->set('comments.mention_resolver', $resolver);

    expect(fn () => Comments::on(PostTestModel::create())->body('hi @user1')->post())
        ->toThrow(InvalidConfigurationException::class, 'comments.mention_resolver');
})->with([
    'a typo' => ['resolver'],
    'a number' => [42],
    'unknown class' => ['App\\Missing\\Resolver'],
    'unknown method' => [[MentionResolverTestFixture::class, 'missing']],
    'not invokable' => [PostTestModel::class],
]);

it('reads a blank resolver as not set, storing the raw handle only (strict config)', function (string $blank): void {
    config()->set('comments.mention_resolver', $blank);

    $comment = Comments::on(PostTestModel::create())->body('hi @user1')->post();

    expect($comment->mentions()->sole()->mentionable_id)->toBeNull();
})->with(['empty' => [''], 'whitespace' => [' ']]);
