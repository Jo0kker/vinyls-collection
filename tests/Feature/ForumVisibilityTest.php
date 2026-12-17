<?php

use App\Models\User;
use TeamTeaTime\Forum\Models\Category;
use TeamTeaTime\Forum\Models\Post;
use TeamTeaTime\Forum\Models\Thread;

function visibilityCategory(bool $private = false): Category
{
    return Category::create([
        'title' => $private ? 'Espace réservé' : 'Espace public',
        'description' => 'Catégorie de test',
        'accepts_threads' => true,
        'is_private' => $private,
        'color_light_mode' => '#3b82f6',
    ]);
}

function visibilityThread(Category $category, User $author, bool $locked = false): Thread
{
    $thread = Thread::create([
        'category_id' => $category->id,
        'author_id' => $author->id,
        'title' => 'Discussion de test',
        'locked' => $locked,
        'pinned' => false,
    ]);

    $post = Post::create([
        'thread_id' => $thread->id,
        'author_id' => $author->id,
        'content' => 'Message de test',
        'sequence' => 1,
    ]);

    $thread->update(['first_post_id' => $post->id, 'last_post_id' => $post->id]);

    return $thread;
}

test('private categories and deleted discussions are hidden from visitors and ordinary members', function () {
    $author = User::factory()->create();
    $private = visibilityCategory(true);
    $privateThread = visibilityThread($private, $author);
    $privateThread->update(['title' => 'Discussion réservée']);
    $publicChild = visibilityCategory();
    $publicChild->appendToNode($private)->save();
    $public = visibilityCategory();
    $deletedThread = visibilityThread($public, $author);
    $deletedThread->delete();

    $this->get(route('forum.category.show', $private->id))->assertNotFound();
    $this->get(route('forum.category.show', $publicChild->id))->assertNotFound();
    $this->get(route('forum.thread.show', $privateThread->id))->assertNotFound();
    $this->get(route('forum.thread.show', $deletedThread->id))->assertNotFound();
    $this->get(route('forum.index'))->assertOk()->assertDontSee('Espace réservé');
    $this->get(route('forum.recent'))->assertOk()->assertDontSee('Discussion réservée');

    $this->actingAs($author);
    $this->get(route('forum.category.show', $private->id))->assertNotFound();
    $this->get(route('forum.thread.show', $privateThread->id))->assertNotFound();
    $this->get(route('forum.thread.show', $deletedThread->id))->assertNotFound();
});

test('a member cannot reply to a locked discussion through the POST route', function () {
    config()->set('services.recaptcha.enabled', false);

    $author = User::factory()->create();
    $thread = visibilityThread(visibilityCategory(), $author, true);

    $this->actingAs($author)
        ->post(route('forum.post.store', $thread->id), ['content' => 'Réponse interdite'])
        ->assertForbidden();

    $this->assertDatabaseMissing('forum_posts', [
        'thread_id' => $thread->id,
        'content' => 'Réponse interdite',
    ]);
});
