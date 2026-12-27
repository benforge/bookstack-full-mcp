<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;

final class CommentCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('comments', 'comment');

        return [
            $tools->listing('comments', '{"commentable_id": 1}'),
            $tools->read('Read a comment and its direct replies by the global comment ID.'),
            $tools->create('Add a comment or reply to a visible BookStack page.', static fn (JsonSchema $schema): array => [
                'page_id' => $schema->integer()->description('The ID of the page.')->required(),
                'reply_to' => $schema->integer()->nullable()->description('Use the local_id of the parent comment on this page. Omit or set to null to start a discussion.'),
                'html' => $schema->string()->description('The comment text as HTML.')->required(),
                'content_ref' => $schema->string()->description('A BookStack reference to a selection on the page.'),
            ]),
            $tools->update('Edit a comment or change its archive status by the global comment ID.', static fn (JsonSchema $schema): array => [
                'html' => $schema->string()->description('The replacement text as HTML.'),
                'archived' => $schema->boolean()->description('Set to true to archive a top-level comment or false to restore it. Omit for replies.'),
            ]),
            $tools->delete('Delete one comment permanently by its global ID. BookStack skips the recycle bin.'),
        ];
    }
}
