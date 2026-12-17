<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Models\Vinyl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DeleteAccountFiles implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;
    public int $tries = 3;
    public int $backoff = 60;

    public function __construct(public array $urls) {}

    public function handle(): void
    {
        $baseUrl = rtrim((string) config('filesystems.disks.s3.url'), '/');
        if ($baseUrl === '') {
            return;
        }

        foreach ($this->urls as $url) {
            if (Vinyl::query()->where('pochette', $url)->exists()
                || User::query()->where('avatar', $url)->exists()
                || Conversation::query()->where('avatar_url', $url)->exists()
                || MessageAttachment::query()->where('url', $url)->exists()) {
                continue;
            }

            if (! str_starts_with($url, $baseUrl.'/')) {
                continue;
            }

            $key = substr($url, strlen($baseUrl) + 1);
            if (! preg_match('~^(avatars|vinyls|messages)/[^/?#]+$~', $key)) {
                continue;
            }

            if (! Storage::disk('s3')->delete($key)) {
                throw new RuntimeException("Could not delete account file: {$key}");
            }
        }
    }
}
