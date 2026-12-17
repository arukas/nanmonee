<?php

namespace App\Console\Commands;

use App\Services\MihomoRuleSetSync;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SyncMihomoRuleSets extends Command
{
    protected $signature = 'rules:sync-mihomo {name? : Only sync one rule set (cn-domain or cn-ip)}';

    protected $description = 'Sync compact .mrs rule sets mirrored by the panel for Mihomo clients';

    public function handle(MihomoRuleSetSync $sync): int
    {
        $only = $this->argument('name');
        try {
            $results = $sync->sync(is_string($only) && $only !== '' ? $only : null);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $failed = false;
        foreach ($results as $name => $result) {
            if ($result['status'] === 'failed') {
                $failed = true;
                $this->error("{$name}: {$result['error']}");

                continue;
            }

            $this->info(sprintf(
                '%s: %s (%d bytes, sha256=%s)',
                $name,
                $result['status'],
                $result['bytes'],
                substr($result['sha256'], 0, 12),
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
