<?php

declare(strict_types=1);

namespace BookStackFullMcp\Console;

use BookStack\Users\Models\User;
use BookStackFullMcp\OAuth\AuthorizationRevocation;
use BookStackFullMcp\OAuth\ClientMetadataDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class RevokeCommand extends Command
{
    protected $signature = 'bookstack-full-mcp:revoke {account : BookStack email or user ID} {--client= : Exact OAuth client ID}';

    protected $description = 'Revoke MCP authorizations and unused codes for a BookStack account.';

    public function handle(): int
    {
        $account = $this->argument('account');
        $user = is_string($account) ? self::findAccount($account) : null;
        if (!$user instanceof User) {
            $this->error('BookStack account not found.');

            return self::FAILURE;
        }

        $option = $this->option('client');
        if ($option === '' || ($option === null && $this->input->hasParameterOption('--client', true))) {
            $this->error('The --client option requires a client ID.');

            return self::FAILURE;
        }

        $client = is_string($option) ? $option : null;
        $counts = AuthorizationRevocation::forAccount($user->id, $client);

        $context = [];
        $context['user_id'] = $user->id;
        $context['client_id'] = ClientMetadataDocument::logIdentifier($client);
        $context['count'] = $counts->authorizations;
        $context['code_count'] = $counts->codes;

        Log::warning('OAuth authorizations revoked by administrator.', $context);
        $this->info(sprintf('Revoked %d authorization(s) and %d unused authorization code(s).', $counts->authorizations, $counts->codes));

        return self::SUCCESS;
    }

    private static function findAccount(string $account): ?User
    {
        return preg_match('/\A[0-9]+\z/', $account) === 1
            ? User::query()->find($account)
            : User::query()->where('email', $account)->first();
    }
}
