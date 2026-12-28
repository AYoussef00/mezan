<?php

namespace App\Support\Documents;

use App\Models\DocumentFolder;
use App\Models\Membership;
use Illuminate\Support\Collection;

/**
 * The nested folder list shown in the document explorer's navigation pane,
 * limited to what a member may open. A folder below one the member can't see
 * is left out, the same way the folder pages themselves are browsed.
 */
final class FolderTree
{
    /**
     * @return array<int, array{id: int, name: string, children: array<int, mixed>}>
     */
    public static function visibleTo(Membership $membership): array
    {
        $byParent = DocumentFolder::query()
            ->where('company_id', $membership->company_id)
            ->orderBy('name')
            ->get(['id', 'company_id', 'parent_folder_id', 'name', 'viewer_member_ids', 'created_by_member_id'])
            ->filter(fn (DocumentFolder $folder) => $folder->isVisibleTo($membership))
            ->groupBy(fn (DocumentFolder $folder) => (int) $folder->parent_folder_id);

        return self::branch($byParent, 0);
    }

    /**
     * @param  Collection<int, covariant Collection<int, DocumentFolder>>  $byParent
     * @return array<int, array{id: int, name: string, children: array<int, mixed>}>
     */
    private static function branch(Collection $byParent, int $parentId): array
    {
        $nodes = [];

        foreach ($byParent->get($parentId) ?? [] as $folder) {
            $nodes[] = [
                'id' => $folder->id,
                'name' => $folder->name,
                'children' => self::branch($byParent, $folder->id),
            ];
        }

        return $nodes;
    }
}
