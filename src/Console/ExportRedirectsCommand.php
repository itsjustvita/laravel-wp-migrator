<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Console;

use Illuminate\Console\Command;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Redirects\Export\ApacheExport;
use ItsJustVita\WpMigrator\Redirects\Export\ExportedRedirect;
use ItsJustVita\WpMigrator\Redirects\Export\NginxExport;
use Symfony\Component\Console\Output\OutputInterface;

class ExportRedirectsCommand extends Command
{
    private const array FORMATS = ['csv', 'nginx', 'apache'];

    protected $signature = 'wp:redirects:export
        {--format=csv : csv, nginx or apache}
        {--output= : Write to this file instead of the console}';

    protected $description = 'Export the redirects table for the web server or a spreadsheet';

    public function handle(): int
    {
        $format = $this->option('format');
        $format = is_string($format) ? $format : '';

        if (! in_array($format, self::FORMATS, true)) {
            $this->components->error(sprintf('Unknown format "%s". Use one of: %s.', $format, implode(', ', self::FORMATS)));

            return self::FAILURE;
        }

        $redirects = [];
        $leftOut = 0;

        foreach (Redirect::query()->orderBy('id')->get() as $redirect) {
            if ($this->isSafe($redirect->from_path) && $this->isSafe($redirect->to_path)) {
                $redirects[] = ExportedRedirect::from($redirect);
            } else {
                $leftOut++;
            }
        }

        // Warnings go to stderr, so a redirected export stays a clean configuration file.
        if ($leftOut > 0 && $format !== 'csv') {
            $this->output->getErrorStyle()->writeln(sprintf(
                '<comment>%d redirects left out: their paths contain line breaks, control characters, quotes or backslashes, which could change the server configuration.</comment>',
                $leftOut,
            ));
        }

        $content = match ($format) {
            'csv' => $this->csv(array_values(Redirect::query()->orderBy('id')->get()->all())),
            'nginx' => (new NginxExport)->render($redirects),
            default => (new ApacheExport)->render($redirects),
        };

        $output = $this->option('output');

        if (is_string($output) && $output !== '') {
            file_put_contents($output, $content);
            $this->components->info(sprintf('%d redirects written to %s', count($redirects), $output));

            return self::SUCCESS;
        }

        $this->output->write($content, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * @param  list<Redirect>  $redirects
     */
    private function csv(array $redirects): string
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return '';
        }

        fputcsv($stream, ['from_path', 'to_path', 'status_code', 'hits'], eol: "\n");

        foreach ($redirects as $redirect) {
            fputcsv($stream, [$redirect->from_path, $redirect->to_path, $redirect->status_code, $redirect->hits], eol: "\n");
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * Paths that could end a line or a quoted string in a server
     * configuration are never written there.
     */
    private function isSafe(string $path): bool
    {
        return preg_match('/[\x00-\x1f\x7f"\\\\]/', $path) !== 1;
    }
}
