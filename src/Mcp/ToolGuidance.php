<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\ToolRegistry;

/**
 * Tells the client which tool to use for the ID of the signed-in account,
 * of a role or of an account, and which tools need the admin scope. A client
 * can load only the tool names and the server instructions at the start.
 * Each text names only the tools of the registry: an instance can disable
 * a family.
 */
final class ToolGuidance
{
    private const string OWN_ACCOUNT = 'bookstack_my_account_read';

    private const string CHOICES = 'bookstack_content_permissions_choices_list';

    private const string RIGHTS = 'Tools act on BookStack with the rights of the signed-in account.';

    // The tools that the description of each list tool names first.
    private const array REFERRALS = [
        'bookstack_roles_list' => [self::CHOICES],
        'bookstack_users_list' => [self::CHOICES, self::OWN_ACCOUNT],
    ];

    public static function instructions(ToolRegistry $registry): string
    {
        return self::sentences([self::OWN_ACCOUNT, self::CHOICES], $registry)
            . self::adminSentence($registry) . self::RIGHTS;
    }

    public static function referral(string $tool, ToolRegistry $registry): string
    {
        return self::sentences(self::REFERRALS[$tool] ?? [], $registry);
    }

    /** @param list<string> $tools */
    private static function sentences(array $tools, ToolRegistry $registry): string
    {
        $text = '';
        foreach ($tools as $tool) {
            if ($registry->has($tool)) {
                $text .= self::sentence($tool) . ' ';
            }
        }

        return $text;
    }

    private static function sentence(string $tool): string
    {
        return $tool === self::OWN_ACCOUNT
            ? 'For the ID and name of the signed-in account, use ' . $tool . '.'
            : 'To choose a role or an account in a permission or owner change, use ' . $tool
                . '. It needs ' . Scopes::WRITE . ', not ' . Scopes::ADMIN . '.';
    }

    private static function adminSentence(ToolRegistry $registry): string
    {
        $tools = [];
        foreach (Catalog::entries() as $entry) {
            if ($entry->scope === Scopes::ADMIN && $registry->has($entry->operation->toolName)) {
                $tools[] = $entry->operation->toolName;
            }
        }

        return $tools === [] ? '' : 'These tools need ' . Scopes::ADMIN . ': ' . implode(', ', $tools) . '. ';
    }
}
