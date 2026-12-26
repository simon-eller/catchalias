<?php
declare(strict_types=1);

namespace Catchalias;

use Catchalias\Store\Aliases;

/** Generates alias addresses (random characters, words, UUID or a custom name). */
final class AliasGenerator
{
    /** Labels are English source strings – translate with t() when displaying. */
    public const FORMATS = [
        'random_characters' => 'Random characters (e.g. k3x9q2mv)',
        'random_words' => 'Random words (e.g. blue.river42)',
        'uuid' => 'UUID',
        'custom' => 'Custom name',
    ];

    /** Local parts that are never used as aliases. */
    public const RESERVED = ['postmaster', 'abuse', 'mailer-daemon', 'hostmaster', 'webmaster', 'noreply', 'no-reply', 'root', 'admin', 'bounce', 'bounces'];

    private const WORDS = [
        'amber', 'apple', 'arrow', 'aspen', 'atlas', 'autumn', 'bamboo', 'basil', 'beach', 'berry', 'birch', 'blaze', 'bloom',
        'blue', 'breeze', 'brick', 'brook', 'cactus', 'canyon', 'cedar', 'cherry', 'cliff', 'cloud', 'clover', 'coast', 'comet',
        'copper', 'coral', 'cotton', 'crane', 'creek', 'crystal', 'daisy', 'dawn', 'delta', 'desert', 'dune', 'eagle', 'echo',
        'ember', 'falcon', 'fern', 'field', 'flame', 'forest', 'fox', 'frost', 'garden', 'glacier', 'golden', 'granite', 'grape',
        'harbor', 'hazel', 'heron', 'hill', 'honey', 'iris', 'island', 'ivory', 'jade', 'jasmine', 'juniper', 'kite', 'lagoon',
        'lake', 'lavender', 'leaf', 'lemon', 'lily', 'lime', 'linen', 'lotus', 'lunar', 'maple', 'marble', 'meadow', 'mint',
        'mist', 'moon', 'moss', 'mountain', 'nectar', 'night', 'oak', 'ocean', 'olive', 'onyx', 'orbit', 'orchid', 'otter',
        'palm', 'pearl', 'pebble', 'pepper', 'pine', 'planet', 'plum', 'polar', 'pond', 'poppy', 'prairie', 'quartz', 'rain',
        'raven', 'reed', 'ridge', 'river', 'robin', 'rose', 'ruby', 'sage', 'sand', 'shadow', 'shell', 'silver', 'sky', 'slate',
        'snow', 'solar', 'spark', 'spring', 'spruce', 'star', 'stone', 'storm', 'summer', 'sun', 'swan', 'thunder', 'tide',
        'tiger', 'timber', 'topaz', 'trail', 'tulip', 'valley', 'velvet', 'violet', 'wave', 'willow', 'wind', 'winter', 'wolf',
    ];

    /** @param string[] $domains */
    public function __construct(private Aliases $aliases, private array $domains, private string $catchallLocal = '')
    {
    }

    public function generate(string $format): string
    {
        return match ($format) {
            'random_words' => self::WORDS[random_int(0, count(self::WORDS) - 1)] . '.'
                . self::WORDS[random_int(0, count(self::WORDS) - 1)] . random_int(10, 99),
            'uuid' => self::uuid(),
            default => Util::randomString(8),
        };
    }

    /** Creates a unique alias. */
    public function create(string $domain, string $format, ?string $customLocal = null, array $extra = []): array
    {
        $domain = strtolower(trim($domain));
        if (!in_array($domain, array_map('strtolower', $this->domains), true)) {
            throw new \InvalidArgumentException(t('Domain is not configured as an alias domain: {domain}', ['domain' => $domain]));
        }
        if ($format === 'custom') {
            $local = strtolower(trim((string)$customLocal));
            $this->validateLocal($local);
            if ($this->aliases->findByEmail($local . '@' . $domain)) {
                throw new \InvalidArgumentException(t('This address already exists.'));
            }
            return $this->aliases->create($local, $domain, $extra);
        }
        for ($i = 0; $i < 10; $i++) {
            $local = $this->generate($format);
            if ($this->aliases->findByEmail($local . '@' . $domain)) {
                continue;
            }
            try {
                return $this->aliases->create($local, $domain, $extra);
            } catch (\PDOException $e) {
                if (!Database::isDuplicate($e)) {
                    throw $e;
                }
            }
        }
        throw new \RuntimeException(t('Could not generate a unique alias.'));
    }

    public function validateLocal(string $local): void
    {
        if (!preg_match('/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/', $local) || str_contains($local, '..')) {
            throw new \InvalidArgumentException(t('Invalid name: allowed are a–z, 0–9, dot, hyphen and underscore (no "+").'));
        }
        if (in_array($local, self::RESERVED, true) || ($this->catchallLocal !== '' && $local === $this->catchallLocal)) {
            throw new \InvalidArgumentException(t('This name is reserved.'));
        }
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
