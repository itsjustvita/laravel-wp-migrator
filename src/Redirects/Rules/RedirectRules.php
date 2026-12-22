<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

use Illuminate\Config\Repository;
use ItsJustVita\WpMigrator\Content\Urls\SiteUrls;
use ItsJustVita\WpMigrator\Source\WpDatabase;
use ItsJustVita\WpMigrator\Support\MalformedSerializedValue;
use ItsJustVita\WpMigrator\Support\Serialized;

/**
 * The redirect rules of the old site from every plugin the package can read.
 * A site that changed its plugin often still holds the rules of the old one,
 * so the rules of active plugins come first.
 */
class RedirectRules
{
    /** @var list<RedirectRule>|null */
    private ?array $rules = null;

    public function __construct(
        private readonly WpDatabase $db,
        private readonly SiteUrls $site,
        private readonly Repository $config,
        private readonly RedirectionSource $redirection,
        private readonly RankMathSource $rankMath,
        private readonly YoastSource $yoast,
        private readonly SafeRedirectManagerSource $safeRedirectManager,
    ) {}

    /**
     * @return list<RedirectRule>
     */
    public function all(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        if (! $this->config->boolean('wp-migrator.redirects.plugin_rules', true)) {
            return $this->rules = [];
        }

        $active = $this->activePlugins();
        $first = [];
        $last = [];

        foreach ([$this->redirection, $this->rankMath, $this->yoast, $this->safeRedirectManager] as $source) {
            if (array_intersect($source->directories(), $active) !== []) {
                array_push($first, ...$source->rules());
            } else {
                array_push($last, ...$source->rules());
            }
        }

        return $this->rules = [...$first, ...$last];
    }

    /**
     * How many rules each plugin has, and how many of them the redirects
     * table cannot hold.
     *
     * @return array<string, array{rules: int, left_out: int}>
     */
    public function counts(): array
    {
        $counts = [];

        foreach ($this->all() as $rule) {
            $counts[$rule->plugin] ??= ['rules' => 0, 'left_out' => 0];
            $counts[$rule->plugin]['rules']++;
            $counts[$rule->plugin]['left_out'] += $rule->obstacle === null ? 0 : 1;
        }

        return $counts;
    }

    /**
     * The other sites rules lead to, with the number of rules, the most
     * frequent first.
     *
     * @return array<string, int>
     */
    public function externalHosts(): array
    {
        $hosts = [];

        foreach ($this->all() as $rule) {
            $host = RuleTarget::host($rule->to);

            if ($host !== null && ! $this->site->isOldHost($host)) {
                $hosts[$host] = ($hosts[$host] ?? 0) + 1;
            }
        }

        arsort($hosts);

        return $hosts;
    }

    /**
     * @return list<string> the directories of the active plugins
     */
    private function activePlugins(): array
    {
        try {
            $plugins = Serialized::decode((string) $this->db->option('active_plugins'));
        } catch (MalformedSerializedValue) {
            return [];
        }

        return array_values(array_map(
            fn (mixed $file): string => is_string($file) ? explode('/', $file)[0] : '',
            is_array($plugins) ? $plugins : [],
        ));
    }
}
