<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

/**
 * Reads the redirect rules one plugin stores in the source database.
 */
interface RuleSource
{
    public function plugin(): string;

    /**
     * The directories the plugin is installed in, to tell whether it is active.
     *
     * @return list<string>
     */
    public function directories(): array;

    /**
     * The rules that are switched on, in the order the plugin tries them.
     *
     * @return list<RedirectRule>
     */
    public function rules(): array;
}
