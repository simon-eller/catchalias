<?php
declare(strict_types=1);

namespace Catchalias;

use Catchalias\Mail\Processor;
use Catchalias\Store\Aliases;

/** Small service container. */
final class App
{
    private static ?App $instance = null;
    private ?Database $db = null;
    private ?Settings $settings = null;

    private function __construct(public array $config)
    {
    }

    public static function boot(?string $configFile = null): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }
        $file = $configFile ?? (getenv('CATCHALIAS_CONFIG') ?: CATCHALIAS_ROOT . '/config/config.php');
        if (!is_file($file)) {
            throw new \RuntimeException(t('config/config.php is missing. Copy config/config.example.php to config/config.php and fill it in.'));
        }
        $config = require $file;
        if (!is_array($config)) {
            throw new \RuntimeException(t('config/config.php must return an array.'));
        }
        $config['domains'] = array_values(array_filter(array_map(
            static fn($d): string => strtolower(trim((string)$d)), (array)($config['domains'] ?? []))));
        date_default_timezone_set((string)($config['app']['timezone'] ?? 'UTC'));
        I18n::setLocale((string)($config['app']['locale'] ?? 'en'));
        self::$instance = new self($config);
        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    public function db(): Database
    {
        if ($this->db === null) {
            $this->db = new Database((array)($this->config['db'] ?? []));
            Migrations::run($this->db);
            // The language chosen in the web interface overrides app.locale
            $language = $this->settings()->get('language');
            if ($language !== '') {
                I18n::setLocale($language);
            }
        }
        return $this->db;
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this->db());
    }

    /** @return string[] */
    public function domains(): array
    {
        return $this->config['domains'];
    }

    public function defaultDomain(): string
    {
        $d = strtolower($this->settings()->get('default_alias_domain'));
        return in_array($d, $this->domains(), true) ? $d : ($this->domains()[0] ?? '');
    }

    public function catchallLocal(): string
    {
        $c = (string)($this->config['mail']['catchall_address'] ?? $this->config['imap']['username'] ?? '');
        $p = strrpos($c, '@');
        return $p === false ? '' : strtolower(substr($c, 0, $p));
    }

    public function generator(): AliasGenerator
    {
        return new AliasGenerator(new Aliases($this->db()), $this->domains(), $this->catchallLocal());
    }

    public function processor(?callable $transport = null): Processor
    {
        return new Processor($this->db(), $this->settings(), $this->config, null, $transport);
    }

    public function baseUrl(): string
    {
        return rtrim((string)($this->config['app']['base_url'] ?? ''), '/');
    }

    public function basePath(): string
    {
        return rtrim((string)parse_url($this->baseUrl(), PHP_URL_PATH), '/');
    }

    /** True for empty values and the placeholders from config.example.php. */
    public static function isPlaceholder(string $value): bool
    {
        return trim($value) === '' || str_contains($value, 'CHANGE-ME') || str_contains($value, 'BITTE-AENDERN');
    }

    /** Hints about an incomplete configuration. @return string[] */
    public function configWarnings(): array
    {
        $w = [];
        $secret = (string)($this->config['app']['secret'] ?? '');
        if (strlen($secret) < 32 || self::isPlaceholder($secret)) {
            $w[] = t('app.secret is not set or too short.');
        }
        if (self::isPlaceholder((string)($this->config['app']['cron_token'] ?? ''))) {
            $w[] = t('app.cron_token is still the example value.');
        }
        if ($this->domains() === []) {
            $w[] = t('No alias domain configured (domains).');
        }
        if (!str_starts_with($this->baseUrl(), 'https://')) {
            $w[] = t('app.base_url should start with https:// (Bitwarden requires HTTPS).');
        }
        return $w;
    }
}
