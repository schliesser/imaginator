<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Configuration;

use Schliesser\Imaginator\Dto\Breakpoint;

final readonly class Settings
{
    public const DEFAULT_LADDER = [320, 420, 560, 740, 980, 1300, 1720, 2000, 2560, 3200, 3840];
    public const DEFAULT_MAX_DIMENSION = 3840;
    /**
     * Highest device-pixel-ratio served: a fixed-height tier ships `min-resolution` sources for
     * 1x..cap, and priority images scale their explicit `sizes` so denser screens pick widths as if
     * at the cap.
     */
    public const DEFAULT_DPR_CAP = 3;
    /**
     * Modern `<source>` format. AVIF is the universal default — broad modern-browser support, best
     * ratio. Every rendered `<picture>` additionally ships a JPEG `<img>` fallback (not selectable
     * here, see {@see DEFAULT_QUALITIES}'s `jpg` entry) for browsers without AVIF/WebP support.
     */
    public const DEFAULT_FORMAT = 'avif';
    /** The only `<source>` formats imaginator emits; anything else falls back to {@see DEFAULT_FORMAT}. */
    public const ALLOWED_FORMATS = ['avif', 'webp'];
    /** `jpg` is the universal `<img>` fallback quality, not a selectable `format`. */
    public const DEFAULT_QUALITIES = ['avif' => 50, 'webp' => 72, 'jpg' => 80];
    public const DEFAULT_LQIP = 'thumbhash';
    public const DEFAULT_BREAKPOINTS = ['xs' => 0, 'sm' => 576, 'md' => 768, 'lg' => 992, 'xl' => 1200];
    /** Non-raster vector formats + gif: served as-is, never run through the ladder/processor. */
    public const DEFAULT_EXCLUDE_EXTENSIONS = ['svg', 'ai', 'eps', 'gif'];

    /**
     * @param int[]               $ladder
     * @param string              $secret    HMAC signing secret derived from the global encryptionKey
     * @param string              $format    single output format (avif|webp), applied uniformly
     * @param array<string, int>  $qualities
     * @param Breakpoint[]        $breakpoints ordered by minWidth ascending; the min-0 entry is the base
     * @param list<string>        $excludeExtensions lowercased file extensions served as-is (no processing)
     * @param array<string, string> $processorOptions provider-specific extras passed through to the
     *                              external processor's {@see \Schliesser\Imaginator\Dto\ExternalConfig}.
     *                              For imaginator-shipped builders only — a third-party builder declares
     *                              `extensionKey` on its attribute and gets its options from its own
     *                              Extension Configuration namespace instead
     */
    public function __construct(
        public array $ladder,
        public int $maxDimension,
        public int $dprCap,
        public string $secret,
        public string $format,
        public array $qualities,
        public string $processor,
        public string $lqip,
        public array $breakpoints,
        public array $excludeExtensions,
        public string $processorBaseUrl = '',
        public string $processorSignKey = '',
        public string $processorSalt = '',
        public string $processorSourceBaseUrl = '',
        public array $processorOptions = [],
    ) {}

    /**
     * @param array<string, mixed> $raw Extension Configuration values (`EXTENSIONS['imaginator']`)
     */
    public static function fromArray(array $raw, string $encryptionKey): self
    {
        $ladder = self::intList($raw['ladder'] ?? null);
        $qualities = self::qualityMap($raw['qualities'] ?? null);
        $excludeExtensions = array_map(
            'strtolower',
            self::stringList($raw['excludeExtensions'] ?? null),
        );

        return new self(
            $ladder !== [] ? $ladder : self::DEFAULT_LADDER,
            (int) ($raw['maxDimension'] ?? self::DEFAULT_MAX_DIMENSION),
            self::dprCap($raw),
            hash_hmac('sha256', 'imaginator-url-signing', $encryptionKey),
            self::format($raw),
            $qualities !== [] ? $qualities : self::DEFAULT_QUALITIES,
            (string) ($raw['processor'] ?? 'local:async'),
            (string) ($raw['lqip'] ?? self::DEFAULT_LQIP),
            self::breakpoints($raw['breakpoints'] ?? null),
            $excludeExtensions !== [] ? $excludeExtensions : self::DEFAULT_EXCLUDE_EXTENSIONS,
            (string) ($raw['processorBaseUrl'] ?? ''),
            (string) ($raw['processorSignKey'] ?? ''),
            (string) ($raw['processorSalt'] ?? ''),
            (string) ($raw['processorSourceBaseUrl'] ?? ''),
            self::optionMap($raw['processorOptions'] ?? null),
        );
    }

    /**
     * `dprCap`, unless the deprecated `fixedHeightDprCap` is set: a hand-set legacy value keeps
     * winning over the `dprCap` default synced from ext_conf_template, so the rename is not breaking.
     *
     * @param array<string, mixed> $raw
     */
    private static function dprCap(array $raw): int
    {
        $legacy = $raw['fixedHeightDprCap'] ?? null;
        if ($legacy !== null && $legacy !== '') {
            // Settings are built per image render: notify once per request (PHP resets static
            // variables per request), not once per image. A readonly class allows no static property.
            static $noticed = false;
            if ($noticed) {
                return (int) $legacy;
            }
            $noticed = true;
            trigger_error(
                'imaginator: the extension setting "fixedHeightDprCap" is deprecated and will be removed in imaginator 2.0. Use "dprCap" instead.',
                E_USER_DEPRECATED,
            );

            return (int) $legacy;
        }

        return (int) ($raw['dprCap'] ?? self::DEFAULT_DPR_CAP);
    }

    /**
     * Provider-specific pass-through options. ext_conf nesting is mixed, so scalar values are
     * coerced to string and non-scalar entries dropped rather than passed through blind. Public:
     * {@see \Schliesser\Imaginator\Imaging\External\ExternalProcessorFactory} applies the same
     * coercion to a builder's own Extension Configuration (attribute `extensionKey`).
     *
     * @return array<string, string>
     */
    public static function optionMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $name => $option) {
            if (is_scalar($option)) {
                $map[(string) $name] = (string) $option;
            }
        }

        return $map;
    }

    /**
     * Parse a `key:px` comma list into {@see Breakpoint}s sorted by minWidth ascending. Entries
     * without a valid `key:px` shape are skipped; an empty result falls back to the default set.
     *
     * @return Breakpoint[]
     */
    private static function breakpoints(mixed $value): array
    {
        $parsed = [];
        foreach (self::stringList($value) as $entry) {
            if (!preg_match('/^([a-z0-9]+):(\d+)$/i', $entry, $m)) {
                continue;
            }
            $parsed[] = new Breakpoint($m[1], (int) $m[2]);
        }
        if ($parsed === []) {
            foreach (self::DEFAULT_BREAKPOINTS as $key => $minWidth) {
                $parsed[] = new Breakpoint($key, $minWidth);
            }
        }
        usort($parsed, static fn(Breakpoint $a, Breakpoint $b): int => $a->minWidth <=> $b->minWidth);

        return $parsed;
    }

    /**
     * Single output format (avif|webp). Prefers the `format` key; for backward-compat with the old
     * multi-format `formats` list, falls back to its first entry. Anything outside {@see ALLOWED_FORMATS}
     * (or unset) resolves to {@see DEFAULT_FORMAT}.
     *
     * @param array<string, mixed> $raw
     */
    private static function format(array $raw): string
    {
        $value = strtolower(trim((string) ($raw['format'] ?? '')));
        if ($value === '') {
            $value = strtolower(self::stringList($raw['formats'] ?? null)[0] ?? '');
        }

        return in_array($value, self::ALLOWED_FORMATS, true) ? $value : self::DEFAULT_FORMAT;
    }

    /** @return int[] */
    private static function intList(mixed $value): array
    {
        return array_map(static fn(string $v): int => (int) $v, self::stringList($value));
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (!is_array($value)) {
            $value = explode(',', (string) $value);
        }

        return array_values(array_filter(array_map(
            static fn(mixed $v): string => trim((string) $v),
            $value,
        ), static fn(string $v): bool => $v !== ''));
    }

    /** @return array<string, int> */
    private static function qualityMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $format => $quality) {
            $map[(string) $format] = (int) $quality;
        }

        return $map;
    }
}
