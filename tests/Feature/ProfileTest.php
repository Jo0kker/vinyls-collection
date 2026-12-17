<?php

use App\Models\Collection;
use App\Models\CollectionVinyl;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Models\Vinyl;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use TeamTeaTime\Forum\Models\Category;
use TeamTeaTime\Forum\Models\Post;
use TeamTeaTime\Forum\Models\Thread;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/profile');

    $response->assertOk();
});

test('profile information can be updated', function () {
    Notification::fake();
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test@example.com', $user->email);
    $this->assertNull($user->email_verified_at);
    Notification::assertSentTo($user, VerifyEmailNotification::class);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    Notification::fake();
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertNotNull($user->refresh()->email_verified_at);
    Notification::assertNothingSent();
});

test('changing email rejects an address already used by another account', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name,
        'email' => $other->email,
    ])->assertSessionHasErrors('email');

    expect($user->fresh()->email)->not->toBe($other->email);
});

test('changing email normalizes case and checks existing addresses without case sensitivity', function () {
    Notification::fake();
    $user = User::factory()->create();
    $other = User::factory()->create(['email' => 'Existing@Example.test']);

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name,
        'email' => ' EXISTING@example.test ',
    ])->assertSessionHasErrors('email');

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name,
        'email' => ' NewAddress@Example.test ',
    ])->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('newaddress@example.test');
    Notification::assertSentTo($user, VerifyEmailNotification::class);
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete('/profile', [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $this->assertGuest();
    $this->assertNull($user->fresh());
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->delete('/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect('/profile');

    $this->assertNotNull($user->fresh());
});

test('deleting an account transfers a shared manual vinyl and keeps its image', function () {
    config()->set('filesystems.disks.s3.url', 'https://cdn.example.test');
    Storage::fake('s3');
    Storage::disk('s3')->put('vinyls/shared.jpg', 'image');

    $creator = User::factory()->create();
    $collector = User::factory()->create();
    $creatorCollection = Collection::factory()->forUser($creator)->create();
    $collectorCollection = Collection::factory()->forUser($collector)->create();
    $vinyl = Vinyl::factory()->create([
        'discogs_id' => null,
        'discogs_type' => null,
        'created_by' => $creator->id,
        'pochette' => 'https://cdn.example.test/vinyls/shared.jpg',
    ]);
    CollectionVinyl::factory()->forCollection($creatorCollection)->forVinyl($vinyl)->create();
    CollectionVinyl::factory()->forCollection($collectorCollection)->forVinyl($vinyl)->create();

    $this->actingAs($creator)->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/');

    expect($creator->fresh())->toBeNull();
    expect($vinyl->fresh()->created_by)->toBe($collector->id);
    expect($collectorCollection->collectionVinyls()->where('vinyl_id', $vinyl->id)->exists())->toBeTrue();
    Storage::disk('s3')->assertExists('vinyls/shared.jpg');
});

test('deleting an account removes unshared manual vinyls and their images', function () {
    config()->set('filesystems.disks.s3.url', 'https://cdn.example.test');
    Storage::fake('s3');
    Storage::disk('s3')->put('vinyls/only.jpg', 'image');
    Storage::disk('s3')->put('avatars/user.jpg', 'avatar');

    $user = User::factory()->create(['avatar' => 'https://cdn.example.test/avatars/user.jpg']);
    $collection = Collection::factory()->forUser($user)->create();
    $vinyl = Vinyl::factory()->create([
        'discogs_id' => null,
        'discogs_type' => null,
        'created_by' => $user->id,
        'pochette' => 'https://cdn.example.test/vinyls/only.jpg',
    ]);
    CollectionVinyl::factory()->forCollection($collection)->forVinyl($vinyl)->count(2)->create();

    $this->actingAs($user)->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/');

    expect($vinyl->fresh())->toBeNull();
    expect($collection->fresh())->toBeNull();
    Storage::disk('s3')->assertMissing('vinyls/only.jpg');
    Storage::disk('s3')->assertMissing('avatars/user.jpg');
});

test('forum content remains under the deleted user placeholder', function () {
    $user = User::factory()->create();
    $category = Category::create([
        'title' => 'Général', 'description' => 'Forum', 'accepts_threads' => true,
        'is_private' => false, 'color_light_mode' => '#3b82f6',
    ]);
    $thread = Thread::create([
        'category_id' => $category->id, 'author_id' => $user->id,
        'title' => 'Sujet', 'pinned' => false, 'locked' => false,
    ]);
    $post = Post::create([
        'thread_id' => $thread->id, 'author_id' => $user->id,
        'content' => 'Contenu', 'sequence' => 1,
    ]);

    $this->actingAs($user)->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/');

    $placeholder = User::where('email', 'deleted-user@vinyls-collection.local')->firstOrFail();
    expect($thread->fresh()->author_id)->toBe($placeholder->id);
    expect($post->fresh()->author_id)->toBe($placeholder->id);
});

test('deleting an account keeps other peoples private messages and removes its attachments', function () {
    config()->set('filesystems.disks.s3.url', 'https://cdn.example.test');
    Storage::fake('s3');
    Storage::disk('s3')->put('messages/own.jpg', 'image');

    $user = User::factory()->create();
    $other = User::factory()->create();
    $conversation = Conversation::create([
        'type' => 'direct',
        'created_by' => $user->id,
    ]);
    DB::table('conversation_participants')->insert([
        ['conversation_id' => $conversation->id, 'user_id' => $user->id],
        ['conversation_id' => $conversation->id, 'user_id' => $other->id],
    ]);
    $ownMessage = Message::create([
        'conversation_id' => $conversation->id,
        'sender_id' => $user->id,
        'content' => 'Mon message privé',
    ]);
    $otherMessage = Message::create([
        'conversation_id' => $conversation->id,
        'sender_id' => $other->id,
        'content' => 'Réponse',
    ]);
    MessageAttachment::create([
        'message_id' => $ownMessage->id,
        'type' => 'image',
        'url' => 'https://cdn.example.test/messages/own.jpg',
    ]);

    $this->actingAs($user)->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/');

    expect($conversation->fresh()->created_by)->toBe($other->id);
    expect($ownMessage->fresh())->toBeNull();
    expect($otherMessage->fresh())->not->toBeNull();
    Storage::disk('s3')->assertMissing('messages/own.jpg');
});

test('deleting an account does not remove a manual vinyl created by another user', function () {
    $creator = User::factory()->create();
    $collector = User::factory()->create();
    $collection = Collection::factory()->forUser($collector)->create();
    $vinyl = Vinyl::factory()->create([
        'discogs_id' => null,
        'discogs_type' => null,
        'created_by' => $creator->id,
    ]);
    CollectionVinyl::factory()->forCollection($collection)->forVinyl($vinyl)->create();

    $this->actingAs($collector)->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/');

    expect($vinyl->fresh()->created_by)->toBe($creator->id);
});
