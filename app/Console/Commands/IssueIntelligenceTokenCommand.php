<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\Auth\ServiceTokenIssuer;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Issues a product service token for the Intelligence API.
 *
 *   php artisan intelligence:issue-token g2g --user-id=9001 --tenants=41,42 --ttl-days=30
 *
 * The token is printed once and never stored. It lets its holder act for every tenant listed until it
 * expires, so hand it to the product's backend over a secure channel and keep it out of the frontend.
 */
class IssueIntelligenceTokenCommand extends Command
{
    protected $signature = 'intelligence:issue-token
        {product : k12, g2g or eb}
        {--user-id= : The product\'s service-account user id (a positive integer; appears in audit rows)}
        {--tenants= : Comma-separated tenant (institute) ids this token may act for}
        {--ttl-days=30 : Lifetime in days}
        {--client-id= : Optional client id}';

    protected $description = 'Issue a product service token for the Intelligence API (shown once, not stored)';

    public function handle(ServiceTokenIssuer $issuer): int
    {
        $tenants = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('tenants'))), 'strlen'));

        foreach ($tenants as $tenant) {
            if (preg_match('/^[1-9][0-9]*$/D', $tenant) !== 1) {
                $this->error("Not a valid tenant id: {$tenant}");

                return self::INVALID;
            }
        }

        $userId = $this->option('user-id');
        if ($userId === null || preg_match('/^[1-9][0-9]*$/D', (string) $userId) !== 1) {
            $this->error('--user-id must be a positive integer.');

            return self::INVALID;
        }

        $days = $this->option('ttl-days');
        if (! is_numeric($days) || (float) $days <= 0) {
            $this->error('--ttl-days must be a positive number.');

            return self::INVALID;
        }

        $clientId = $this->option('client-id');

        try {
            $token = $issuer->issue(
                (string) $this->argument('product'),
                (int) $userId,
                array_map('intval', $tenants),
                (int) round((float) $days * 86400),
                $clientId !== null && $clientId !== '' ? (int) $clientId : null,
            );
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line($token);
        $this->newLine();
        $this->warn('Shown once and not stored. Keep it out of any frontend, and send it to the product backend over a secure channel.');

        return self::SUCCESS;
    }
}
