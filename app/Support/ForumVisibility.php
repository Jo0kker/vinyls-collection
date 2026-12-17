<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use TeamTeaTime\Forum\Models\Category;
use TeamTeaTime\Forum\Models\Thread;

class ForumVisibility
{
    public static function canModerate(): bool
    {
        return auth()->check()
            && auth()->user()->roles()->whereIn('name', ['admin', 'moderator'])->exists();
    }

    public static function categories(Builder|Relation $query): Builder|Relation
    {
        if (self::canModerate()) {
            return $query;
        }

        // A public child of a private category is private too.
        return $query->whereNotExists(function ($subquery) {
            $subquery->selectRaw('1')
                ->from('forum_categories as private_ancestors')
                ->where('private_ancestors.is_private', true)
                ->whereColumn('private_ancestors._lft', '<=', 'forum_categories._lft')
                ->whereColumn('private_ancestors._rgt', '>=', 'forum_categories._rgt');
        });
    }

    public static function threads(Builder $query): Builder
    {
        if (self::canModerate()) {
            return $query;
        }

        return $query->whereHas('category', fn (Builder $category) => self::categories($category));
    }

    public static function categoryOrFail(int $id): Category
    {
        return self::categories(Category::query())->findOrFail($id);
    }

    public static function threadOrFail(int $id, bool $includeDeletedForModerators = false): Thread
    {
        $query = Thread::query();

        if ($includeDeletedForModerators && self::canModerate()) {
            $query->withTrashed();
        }

        return self::threads($query)->findOrFail($id);
    }
}
