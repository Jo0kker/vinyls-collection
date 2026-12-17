<?php

namespace App\Services;

use App\Jobs\DeleteAccountFiles;
use App\Models\CollectionVinyl;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Models\Vinyl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DeleteUserAccount
{
    public function delete(User $user): void
    {
        $files = DB::transaction(function () use ($user): array {
            // Serialize account removal with other changes to this user.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $files = array_filter([$user->avatar]);

            $this->transferForumContent($user);
            $this->removePrivateContent($user, $files);
            $this->removeCollectionsAndVinyls($user, $files);

            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            if (Schema::hasTable('notifications')) {
                DB::table('notifications')
                    ->where('notifiable_type', $user->getMorphClass())
                    ->where('notifiable_id', $user->id)
                    ->delete();
            }
            if (Schema::hasTable('personal_access_tokens')) {
                $user->tokens()->delete();
            }

            $user->deleteOrFail();

            return array_values(array_unique($files));
        });

        foreach (array_chunk($files, 25) as $batch) {
            DeleteAccountFiles::dispatch($batch);
        }
    }

    private function transferForumContent(User $user): void
    {
        if (! $user->forumThreads()->withTrashed()->exists()
            && ! $user->forumPosts()->withTrashed()->exists()) {
            DB::table('forum_threads_read')->where('user_id', $user->id)->delete();
            return;
        }

        $placeholder = User::firstOrCreate(
            ['email' => 'deleted-user@vinyls-collection.local'],
            [
                'name' => 'Utilisateur supprimé',
                'password' => Str::random(64),
                'profile_public' => false,
            ],
        );

        if ($placeholder->email_verified_at === null) {
            $placeholder->email_verified_at = now();
            $placeholder->save();
        }

        $user->forumThreads()->withTrashed()->update(['author_id' => $placeholder->id]);
        $user->forumPosts()->withTrashed()->update(['author_id' => $placeholder->id]);
        DB::table('forum_threads_read')->where('user_id', $user->id)->delete();
    }

    private function removePrivateContent(User $user, array &$files): void
    {
        $ownedConversationIds = DB::table('conversations')
            ->where('created_by', $user->id)
            ->pluck('id');

        foreach ($ownedConversationIds as $conversationId) {
            $newOwner = DB::table('conversation_participants')
                ->where('conversation_id', $conversationId)
                ->where('user_id', '!=', $user->id)
                ->orderBy('id')
                ->value('user_id');

            if ($newOwner) {
                DB::table('conversations')->where('id', $conversationId)->update(['created_by' => $newOwner]);
            }
        }

        $deletedConversationIds = DB::table('conversations')
            ->where('created_by', $user->id)
            ->pluck('id');

        $files = array_merge($files, MessageAttachment::query()
            ->join('messages', 'messages.id', '=', 'message_attachments.message_id')
            ->where(function ($query) use ($user, $deletedConversationIds): void {
                $query->where('messages.sender_id', $user->id)
                    ->orWhereIn('messages.conversation_id', $deletedConversationIds);
            })
            ->pluck('message_attachments.url')
            ->all());

        if ($user->avatar) {
            DB::table('conversations')->where('avatar_url', $user->avatar)->update(['avatar_url' => null]);
        }

        DB::table('conversations')->whereIn('id', $deletedConversationIds)->delete();
        DB::table('support_ticket_replies')->where('user_id', $user->id)->delete();
        DB::table('support_tickets')
            ->where('user_id', $user->id)
            ->orWhereRaw('LOWER(email) = ?', [mb_strtolower($user->email)])
            ->delete();
        // Other conversations and their other participants' messages remain.
        // The user's own messages and participant rows cascade on user deletion.
    }

    private function removeCollectionsAndVinyls(User $user, array &$files): void
    {
        $vinylIds = CollectionVinyl::query()
            ->where('user_id', $user->id)
            ->pluck('vinyl_id')
            ->merge(Vinyl::query()->where('created_by', $user->id)->pluck('id'))
            ->unique()
            ->values();

        CollectionVinyl::query()->where('user_id', $user->id)->delete();
        // Bulk deletion skips Collection's deleting hook. We resolve all orphan
        // vinyls below, including multiple copies in one or several collections.
        $user->collections()->delete();

        Vinyl::query()->whereIn('id', $vinylIds)->lockForUpdate()->chunkById(100, function ($vinyls) use ($user, &$files): void {
            foreach ($vinyls as $vinyl) {
                $newOwner = CollectionVinyl::query()
                    ->where('vinyl_id', $vinyl->id)
                    ->where('user_id', '!=', $user->id)
                    ->orderBy('id')
                    ->value('user_id');

                if ($newOwner) {
                    if ($vinyl->created_by === $user->id) {
                        $vinyl->update(['created_by' => $newOwner]);
                    }
                    continue;
                }

                // A manual vinyl created by another user remains that user's
                // creation even if the departing user held its last copy.
                if ($vinyl->created_by !== null && $vinyl->created_by !== $user->id) {
                    continue;
                }

                if ($vinyl->pochette) {
                    $files[] = $vinyl->pochette;
                }
                $vinyl->delete();
            }
        });
    }
}
