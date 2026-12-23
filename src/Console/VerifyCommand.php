<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Console;

use Illuminate\Config\Repository;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory as HttpFactory;
use InvalidArgumentException;
use ItsJustVita\WpMigrator\Content\Urls\SiteUrls;
use ItsJustVita\WpMigrator\Models\ImportMapEntry;
use ItsJustVita\WpMigrator\Source\WpDatabase;
use ItsJustVita\WpMigrator\Verify\NewSite;
use ItsJustVita\WpMigrator\Verify\Verification;
use ItsJustVita\WpMigrator\Verify\Verifier;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class VerifyCommand extends Command
{
    private const int SHOWN = 10;

    protected $signature = 'wp:verify
        {--url= : The address the new site answers at; defaults to app.url}';

    protected $description = 'Request every old address on the new site and report what does not lead to its content';

    public function handle(WpDatabase $db, SiteUrls $urls, HttpFactory $http, Repository $config, Verifier $verifier): int
    {
        try {
            $db->ping();
        } catch (Throwable $exception) {
            $this->components->error(sprintf('Cannot open the source connection "%s": %s', $db->connectionName(), $exception->getMessage()));

            return self::FAILURE;
        }

        if (! $this->isImported()) {
            $this->components->error('Nothing is imported yet. Run php artisan wp:import first.');

            return self::FAILURE;
        }

        $app = $config->get('app.url');
        $app = is_string($app) ? $app : null;
        $url = $this->option('url');

        try {
            $site = new NewSite($http, is_string($url) && $url !== '' ? $url : (string) $app, $app);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage().' Pass the address the new site answers at as --url.');

            return self::FAILURE;
        }

        $obstacle = $site->obstacle();

        if ($obstacle !== null) {
            $this->components->error(OutputFormatter::escape($obstacle));

            return self::FAILURE;
        }

        $this->components->info('Checking '.$site->url());

        if ($urls->isOldHost($site->host())) {
            $this->components->warn('This is also the address of the old site. Until it points to the new one, pass the address the new site answers at as --url.');
        }

        $result = $verifier->verify($site, new ConsoleProgress($this->output));
        $this->show($result);
        $this->components->info('Report written to '.$result->save($config->string('wp-migrator.report.directory')));

        if ($result->redirectsAreOff()) {
            $this->components->warn('None of the redirects works. Register the RedirectMissingPages middleware, or load the exported redirects in the web server.');
        }

        if (! $result->passed()) {
            $this->components->error('Some old addresses do not lead to their content.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function isImported(): bool
    {
        $entry = new ImportMapEntry;

        return $entry->getConnection()->getSchemaBuilder()->hasTable($entry->getTable()) && $entry->newQuery()->exists();
    }

    private function show(Verification $result): void
    {
        foreach ($result->counts() as $name => $count) {
            $this->components->twoColumnDetail($name, (string) $count);
        }

        foreach ($result->problems() as $heading => $problems) {
            $this->newLine();
            $this->line(' <options=bold>'.$heading.'</>');

            foreach (array_slice($problems, 0, self::SHOWN) as $problem) {
                $this->line('  '.OutputFormatter::escape(str_replace('`', '', $problem)));
            }

            if (count($problems) > self::SHOWN) {
                $this->line(sprintf('  … and %d more in the report', count($problems) - self::SHOWN));
            }
        }

        $this->newLine();
    }
}
