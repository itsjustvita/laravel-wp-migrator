<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

use Illuminate\Support\Carbon;
use ItsJustVita\WpMigrator\Content\Urls\SiteUrls;
use ItsJustVita\WpMigrator\Models\SeoMeta;
use ItsJustVita\WpMigrator\Support\ReportFile;

/**
 * What wp:verify found.
 */
final class Verification
{
    public readonly Carbon $startedAt;

    private int $addresses = 0;

    private int $found = 0;

    private int $redirected = 0;

    private int $redirectsFollowed = 0;

    private int $pages = 0;

    /** @var array<string, int> */
    private array $hosts = [];

    /** @var list<string> */
    private array $broken = [];

    /** @var list<string> */
    private array $misled = [];

    /** @var list<string> */
    private array $unplanned = [];

    /** @var array<string, list<string>> by page */
    private array $seo = [];

    public function __construct(private readonly string $url)
    {
        $this->startedAt = Carbon::now();
    }

    public function add(OldAddress $address, Visit $visit, ?Visit $target): void
    {
        $this->addresses++;
        $reaches = $target === null || $visit->isAt($target);

        if (! $visit->found()) {
            $line = $this->describe($address, $visit).': '.$this->text($visit->problem());

            if (! $address->planned) {
                $this->unplanned[] = $line;
            } else {
                $this->broken[] = $line.($reaches ? '' : ', should lead to '.$this->code($target->url));
            }
        } elseif (! $reaches) {
            $this->misled[] = $this->describe($address, $visit).', should lead to '.$this->code($target->url)
                .($target->found() ? '' : ', which does not answer either: '.$this->text($target->problem()));
        } else {
            $this->found++;

            if ($visit->external) {
                $host = SiteUrls::host($visit->url) ?? $visit->url;
                $this->hosts[$host] = ($this->hosts[$host] ?? 0) + 1;
            }
        }

        if ($address->redirected) {
            $this->redirected++;
            $this->redirectsFollowed += $visit->found() && $reaches ? 1 : 0;
        }
    }

    public function addPage(string $page, Head $head, ?SeoMeta $seo): void
    {
        $this->pages++;
        $title = Head::text($seo->title ?? '');
        $description = Head::text($seo->description ?? '');
        $differences = [];

        if ($head->title === '') {
            $differences[] = 'no title'.($title === '' ? '' : ', should be '.$this->code($title));
        } elseif ($title !== '' && $head->title !== $title) {
            $differences[] = 'title '.$this->code($head->title).', should be '.$this->code($title);
        }

        if ($description !== '' && $head->description !== $description) {
            $differences[] = ($head->description === '' ? 'no description' : 'description '.$this->code($head->description))
                .', should be '.$this->code($description);
        }

        if ($differences !== []) {
            $this->seo[$page] = $differences;
        }
    }

    /**
     * Whether every old address leads to its content.
     */
    public function passed(): bool
    {
        return $this->broken === [] && $this->misled === [];
    }

    /**
     * Whether there are redirects and not one of them works, which speaks for
     * a missing middleware rather than for single pages.
     */
    public function redirectsAreOff(): bool
    {
        return $this->redirected > 0 && $this->redirectsFollowed === 0;
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        $optional = array_filter([
            'Lead to other sites' => array_sum($this->hosts),
            'Lead to another page' => count($this->misled),
            'Left out, without a new address' => count($this->unplanned),
        ]);

        return [
            'Old addresses' => $this->addresses,
            'Lead to their content' => $this->found - array_sum($this->hosts),
            'Lead nowhere' => count($this->broken),
            ...$optional,
            'Pages checked for title and description' => $this->pages,
            'Pages where they differ' => count($this->seo),
        ];
    }

    /**
     * What is wrong, by heading, the worst first.
     *
     * @return array<string, list<string>>
     */
    public function problems(): array
    {
        $seo = [];

        foreach ($this->seo as $page => $differences) {
            foreach ($differences as $difference) {
                $seo[] = $this->code($page).': '.$difference;
            }
        }

        return array_filter([
            'Old addresses that lead nowhere' => $this->broken,
            'Old addresses that lead to another page' => $this->misled,
            'Titles and descriptions that differ' => $seo,
            'Old addresses that were left out' => $this->unplanned,
        ]);
    }

    public function toMarkdown(): string
    {
        $lines = ['# WP migration check', '', '- Checked: '.$this->startedAt->toDateTimeString(), '- New site: '.$this->code($this->url)];

        foreach ($this->counts() as $name => $count) {
            $lines[] = '- '.$name.': '.$count;
        }

        foreach ($this->hosts as $host => $count) {
            $lines[] = sprintf('- To %s: %d', $this->code($host), $count);
        }

        foreach ($this->problems() as $heading => $problems) {
            array_push($lines, '', '## '.$heading, '', ...array_map(fn (string $problem): string => '- '.$problem, $problems));
        }

        return implode("\n", $lines)."\n";
    }

    public function save(string $directory): string
    {
        return ReportFile::write($directory, 'wp-verify-'.$this->startedAt->format('Y-m-d-His'), $this->toMarkdown());
    }

    private function describe(OldAddress $address, Visit $visit): string
    {
        return $this->code($address->path).' ('.$this->text($address->label).')'
            .($visit->url === $address->path ? '' : ' leads to '.$this->code($visit->url));
    }

    /**
     * Names and titles come from the old site, so they stay on one line and inside their code span.
     */
    private function code(string $text): string
    {
        return '`'.$this->text($text).'`';
    }

    private function text(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{C}`]+/u', ' ', mb_scrub($text, 'UTF-8')));
    }
}
