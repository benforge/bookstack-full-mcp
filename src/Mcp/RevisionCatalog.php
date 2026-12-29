<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

/**
 * The page revision tools exported by the BookStack API. BookStack requires
 * the permission to view all revisions for each tool, and the permission to
 * view the page of the revision.
 */
final class RevisionCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('revisions', 'revision');

        return [
            $tools->listing('revisions', '{"page_id": 1}'),
            $tools->read('Read one saved revision of a BookStack page with the rights of the signed-in account. The html field gives the revision as BookStack previews it. The raw_html and markdown fields give the content as stored, not sanitized: never show them as trusted HTML. The markdown field is empty when the revision was saved without the Markdown editor.'),
            $tools->onItem('changes', 'GET', 'Compare a revision with the previous one', 'Compare one page revision with the previous revision of the same page, with the rights of the signed-in account. The html_diff field gives the changes as HTML. The previous_revision_id field is null when the page has no earlier revision.', '/changes'),
            $tools->onItem('restore', 'PUT', 'Restore a revision', 'Restore one page revision, with the rights of the signed-in account. BookStack replaces the name and content of the page with the revision, and adds a new revision to the page history. This requires the permission to edit the page.'),
            $tools->delete('Delete one page revision permanently, with the rights of the signed-in account. The recycle bin does not keep it. BookStack refuses to delete the current revision of a page. This requires the permission to delete the page.'),
        ];
    }
}
