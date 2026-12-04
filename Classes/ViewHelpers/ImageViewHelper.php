<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\ViewHelpers;

use Schliesser\Imaginator\Configuration\SettingsFactory;
use Schliesser\Imaginator\Dto\AspectRatio;
use Schliesser\Imaginator\Dto\BreakpointRatio;
use Schliesser\Imaginator\Dto\ImageRenderRequest;
use Schliesser\Imaginator\Imaging\CropResolver;
use Schliesser\Imaginator\Imaging\ImageProcessorInterface;
use Schliesser\Imaginator\Lqip\LqipGeneratorFactory;
use Schliesser\Imaginator\Rendering\PictureRenderer;
use Schliesser\Imaginator\Service\DprTierExpander;
use Schliesser\Imaginator\Service\RatioMapResolver;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Extbase\Service\ImageService;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Thin Fluid entry point: resolve the FAL file, turn the aspectRatio argument into a per-breakpoint
 * ratio map and delegate to {@see PictureRenderer}. No measuring, no JS dependency for correctness.
 *
 * Examples
 * ========
 *
 * Namespace (or add it to your global Fluid namespaces)::
 *
 *    <html xmlns:i="http://typo3.org/ns/Schliesser/Imaginator/ViewHelpers" data-namespace-typo3-fluid="true">
 *
 * Single ratio — renders an ``<img>`` with the width-ladder ``srcset`` and ``sizes="auto"``::
 *
 *    <i:image src="fileadmin/demo/single.jpg" aspectRatio="16:9" alt="Single ratio" />
 *
 * FAL file reference from a content element (crop variant ratio applies when aspectRatio is omitted)::
 *
 *    <i:image image="{data.assets.0}" alt="{data.assets.0.alternative}" />
 *
 * Priority/LCP image — eager loading, ``fetchpriority="high"`` and a ``<head>`` preload link::
 *
 *    <i:image src="fileadmin/demo/hero.jpg" aspectRatio="16:9" alt="LCP hero" priority="1" />
 *
 * Fixed CSS height (full-bleed hero: width climbs the ladder, height stays pinned)::
 *
 *    <i:image src="fileadmin/demo/hero.jpg" aspectRatio="600px" alt="Fixed-height hero" />
 *
 * Per-breakpoint ratio map — renders a ``<picture>`` with one ``<source media>`` per breakpoint;
 * keys are configured breakpoint aliases or literal min-widths in px::
 *
 *    <i:image src="fileadmin/demo/banner.jpg" aspectRatio="{xs: '16:9', lg: '600px'}" alt="Art-directed banner" />
 *
 * A FileReference's ``imaginator_priority`` field (Auto/Yes/No, editable per usage in the
 * backend) overrides the ``priority`` argument above: ``auto`` leaves the template's value
 * untouched, ``yes``/``no`` always win, regardless of what the template passed.
 */
final class ImageViewHelper extends AbstractViewHelper
{
    /** Shared identifier so every LQIP rule lands in one merged `<style>`. */
    private const LQIP_STYLE_IDENTIFIER = 'imaginator-lqip';

    /** Shared identifier so the sizes="auto" polyfill is queued at most once per page. */
    private const AUTOSIZES_IDENTIFIER = 'imaginator-autosizes';

    protected $escapeOutput = false;

    public function __construct(
        private readonly ImageService $imageService,
        private readonly PictureRenderer $renderer,
        private readonly ImageProcessorInterface $processor,
        private readonly SettingsFactory $settingsFactory,
        private readonly LqipGeneratorFactory $lqipFactory,
        private readonly AssetCollector $assetCollector,
        private readonly PageRenderer $pageRenderer,
        private readonly CropResolver $cropResolver,
        private readonly RatioMapResolver $ratioMapResolver,
        private readonly DprTierExpander $dprTierExpander,
    ) {}

    public function initializeArguments(): void
    {
        $this->registerArgument('src', 'string', 'File path or uid', false, '');
        $this->registerArgument('image', 'object', 'A FAL File or FileReference object', false, null);
        $this->registerArgument('treatIdAsReference', 'bool', 'Treat src as sys_file_reference uid', false, false);
        $this->registerArgument('aspectRatio', 'mixed', 'Ratio "16:9", a fixed CSS height "600px" (full-bleed hero: width climbs the ladder, height pinned), a {breakpoint: ratio|height} map, or the raw aspect_ratio JSON; omit to use the crop variant ratio (reference) or the original image ratio', false, null);
        $this->registerArgument('cropVariant', 'string', 'FAL crop variant', false, 'default');
        $this->registerArgument('alt', 'string', 'Alternative text', false, '');
        $this->registerArgument('title', 'string', 'Title attribute', false, null);
        $this->registerArgument('class', 'string', 'CSS class', false, null);
        $this->registerArgument('priority', 'bool', 'LCP image: eager + fetchpriority=high. May be overridden per usage by the FileReference\'s imaginator_priority field', false, false);
    }

    public function render(): string
    {
        $file = $this->imageService->getImage(
            (string) ($this->arguments['src'] ?? ''),
            $this->arguments['image'] ?? null,
            (bool) ($this->arguments['treatIdAsReference'] ?? false),
        );
        // getImage() is typed as the bare FileInterface, which declares neither getUid() nor
        // getOriginalFile(); in practice it returns a File or FileReference. Narrow so those calls
        // are type-safe (and fail loudly on the impossible case).
        if (!$file instanceof File && !$file instanceof FileReference) {
            throw new \RuntimeException('imaginator: unsupported image resource ' . $file::class, 1718000001);
        }
        $isReference = $file instanceof FileReference;
        $original = $isReference ? $file->getOriginalFile() : $file;
        $cropVariant = (string) $this->arguments['cropVariant'];
        $settings = $this->settingsFactory->create();
        $priority = $this->resolvePriority($isReference, $file);

        // Vector/animated formats (svg, ai, eps, gif by default) carry no meaningful width ladder and must
        // not be transcoded: serve the original file verbatim as a plain <img>.
        if (in_array(strtolower($original->getExtension()), $settings->excludeExtensions, true)) {
            return $this->renderer->renderPassthrough(
                (string) $original->getPublicUrl(),
                (string) $this->arguments['alt'],
                $this->arguments['class'] !== null ? (string) $this->arguments['class'] : null,
                $priority,
                $this->arguments['title'] !== null ? (string) $this->arguments['title'] : null,
            );
        }

        // Bound the ladder by the croppable region (the crop area for references), so the
        // LadderFactory width+height clamp yields the fitted-rect width per breakpoint ratio.
        $resolution = $this->cropResolver->resolve($isReference, $file->getUid(), $cropVariant);
        $sourceWidth = $resolution->sourceWidth;
        $sourceHeight = $resolution->sourceHeight;

        // Per-DPR expansion: each fixed-height tier becomes 1x..cap min-resolution sources so a hero
        // serves its pinned height at the device's real pixel ratio. Ratio tiers pass through.
        $breakpoints = $this->dprTierExpander->expand(
            $this->breakpoints($this->arguments['aspectRatio'], $settings->breakpoints, $sourceWidth, $sourceHeight),
            $settings->dprCap,
            $priority,
        );

        $request = new ImageRenderRequest(
            isReference: $isReference,
            uid: $file->getUid(),
            sourceWidth: $sourceWidth,
            sourceHeight: $sourceHeight,
            cropVariant: $cropVariant,
            breakpoints: $breakpoints,
            format: $settings->format,
            quality: $settings->qualities[$settings->format] ?? 80,
            alt: (string) $this->arguments['alt'],
            class: $this->arguments['class'] !== null ? (string) $this->arguments['class'] : null,
            priority: $priority,
            // Editors can switch the placeholder off per file (metadata, all languages). Checked before
            // any placeholder lookup; the metadata itself is already loaded by the crop resolution.
            lqipClass: $original->getProperty('imaginator_lqip_disabled')
                ? null
                : $this->registerLqip($this->lqipFactory->get($settings->lqip)->generate($original)),
            title: $this->arguments['title'] !== null ? (string) $this->arguments['title'] : null,
            dprCap: $settings->dprCap,
        );

        // Priority/LCP images get a <head> preload so the request is discoverable immediately.
        foreach ($this->renderer->preloadLinks($request, $this->processor) as $link) {
            $this->pageRenderer->addHeaderData($link);
        }

        // Every processed image emits sizes="auto"; queue the Safari/iOS polyfill so non-supporting
        // browsers pick a right-sized candidate instead of the 100vw fallback.
        $this->registerAutoSizesPolyfill();

        return $this->renderer->render($request, $this->processor);
    }

    /**
     * Register the LQIP rule in a single, deduplicated, nonce-able inline stylesheet (rendered in
     * one `<style>` by the PageRenderer/AssetRenderer) and return the class that selects it.
     * Returns null when there is no placeholder.
     */
    private function registerLqip(?string $lqip): ?string
    {
        if ($lqip === null || $lqip === '') {
            return null;
        }
        $class = 'imaginator-lqip-' . substr(sha1($lqip), 0, 12);
        $declaration = str_starts_with($lqip, 'data:')
            ? 'background-image:url(' . $lqip . ');background-size:cover'
            : 'background:' . $lqip;
        $rule = '.' . $class . '{' . $declaration . '}';

        // All placeholders accumulate under ONE identifier, so the AssetRenderer emits a single
        // `<style>` for the whole page instead of one per image. The class is a content hash, so
        // checking for its selector dedups identical placeholders shared across images.
        $existing = $this->assetCollector->getInlineStyleSheets()[self::LQIP_STYLE_IDENTIFIER]['source'] ?? '';
        if (!str_contains($existing, '.' . $class . '{')) {
            $options = (new Typo3Version())->getMajorVersion() >= 14
                ? ['csp' => true]
                : ['useNonce' => true];
            $this->assetCollector->addInlineStyleSheet(
                self::LQIP_STYLE_IDENTIFIER,
                $existing . $rule,
                [],
                $options,
            );
        }

        return $class;
    }

    /**
     * Queue the vendored `sizes="auto"` polyfill (Shopify/autosizes) — only when a processed image
     * is actually rendered, so a page without `<i:image>` ships no extra JS. The script self-detects
     * native support and backs off; it only touches `<img loading="lazy" sizes="auto">`, so it never
     * affects priority/LCP images (those carry `sizes="100vw"` + `loading="eager"`).
     *
     * head-priority + `async`: discovered early enough to intercept image loads, never render-blocking
     * (sharpness is server-side, so deferring this enhancement is safe). The AssetCollector dedups by
     * identifier, so repeated images on one page register it exactly once.
     *
     * The `<script>` is nonce-tagged for a strict Content-Security-Policy: v14 takes `csp`, v13 the
     * (now-deprecated) `useNonce` — same split the LQIP `<style>` uses above.
     */
    private function registerAutoSizesPolyfill(): void
    {
        $cspOption = (new Typo3Version())->getMajorVersion() >= 14
            ? ['csp' => true]
            : ['useNonce' => true];
        $this->assetCollector->addJavaScript(
            self::AUTOSIZES_IDENTIFIER,
            'EXT:imaginator/Resources/Public/JavaScript/frontend/autosizes.js',
            ['async' => 'async'],
            ['priority' => true] + $cspOption,
        );
    }

    /**
     * The `priority` argument is the template's default; a FileReference's `imaginator_priority`
     * field lets an editor override it per usage. `auto` (or no reference) leaves the template's
     * value untouched; `yes`/`no` always win over it, regardless of what the template passed.
     */
    private function resolvePriority(bool $isReference, File|FileReference $file): bool
    {
        // hasProperty() first: core's FileReference::getProperty() throws for unknown keys, e.g. before
        // the DB schema update or for a reference built from a partial row.
        $override = $isReference && $file->hasProperty('imaginator_priority')
            ? (string) $file->getProperty('imaginator_priority')
            : 'auto';

        return match ($override) {
            'yes' => true,
            'no' => false,
            default => (bool) $this->arguments['priority'],
        };
    }

    /**
     * Turn the `aspectRatio` argument into per-breakpoint ratios: a single ratio ("16:9") or a
     * {breakpoint: ratio} map; otherwise the croppable region's native ratio.
     *
     * @param \Schliesser\Imaginator\Dto\Breakpoint[] $configuredBreakpoints design-system breakpoints (alias → min-width)
     * @return BreakpointRatio[]
     */
    private function breakpoints(mixed $aspectRatio, array $configuredBreakpoints, int $sourceWidth, int $sourceHeight): array
    {
        // A {breakpoint: ratio} map arrives either as a Fluid array (inline
        // {md: '4:3'}) or as the raw `aspect_ratio` DB column's JSON string bound straight into the
        // tag — no DataProcessor step in between. Keys are configured breakpoint aliases (md, lg, …)
        // or literal min-widths in px (768, key 0 = base); the resolver turns them into largest-first
        // <source media="(min-width:Npx)"> tiers, never leaking a raw alias as a media string. An
        // empty result (all keys unknown / ratios `auto`) falls through to the native ratio below so
        // the renderer never receives an empty breakpoint set.
        if (is_string($aspectRatio) && str_starts_with(ltrim($aspectRatio), '{')) {
            $resolved = $this->ratioMapResolver->fromJson($aspectRatio, $configuredBreakpoints);
            if ($resolved !== []) {
                return $resolved;
            }
        } elseif (is_array($aspectRatio)) {
            $resolved = $this->ratioMapResolver->fromMap($aspectRatio, $configuredBreakpoints);
            if ($resolved !== []) {
                return $resolved;
            }
        } elseif ($aspectRatio !== null && $aspectRatio !== '') {
            // A single scalar: either a "16:9" ratio or a fixed CSS height ("600px"/"600") for a
            // full-bleed hero whose width climbs the ladder while height stays pinned. `auto`/empty
            // returns null and falls through to the native ratio below.
            $spec = $this->ratioMapResolver->parseSpec((string) $aspectRatio);
            if ($spec instanceof AspectRatio) {
                return [new BreakpointRatio($spec)];
            }
            if (is_int($spec)) {
                return [new BreakpointRatio(fixedHeight: $spec)];
            }
        }

        // Nothing usable: use the croppable region's own ratio (crop area for a reference, else
        // the original image), so nothing is cropped beyond what the editor already chose.
        return [new BreakpointRatio(new AspectRatio(max(1, $sourceWidth), max(1, $sourceHeight)))];
    }
}
