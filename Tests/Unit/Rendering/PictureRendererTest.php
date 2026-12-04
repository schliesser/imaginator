<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Rendering;

use PHPUnit\Framework\TestCase;
use Schliesser\Imaginator\Dto\AspectRatio;
use Schliesser\Imaginator\Dto\BreakpointRatio;
use Schliesser\Imaginator\Dto\ImageRenderRequest;
use Schliesser\Imaginator\Dto\ImageVariant;
use Schliesser\Imaginator\Dto\ProcessedImage;
use Schliesser\Imaginator\Imaging\ImageProcessorInterface;
use Schliesser\Imaginator\Ladder\LadderFactory;
use Schliesser\Imaginator\Rendering\PictureRenderer;

final class PictureRendererTest extends TestCase
{
    private function renderer(): PictureRenderer
    {
        return new PictureRenderer(new LadderFactory([320, 640], 2000));
    }

    private function fakeProcessor(): ImageProcessorInterface
    {
        return new class implements ImageProcessorInterface {
            public function buildUrl(ImageVariant $variant): string
            {
                return sprintf('/img/%d/%dx%d.%s', $variant->uid, $variant->width, $variant->height, $variant->format);
            }

            public function isOffloaded(): bool
            {
                return false;
            }

            public function materialize(ImageVariant $variant): ProcessedImage
            {
                throw new \LogicException('not used in render tests', 1717600300);
            }
        };
    }

    public function testSingleRatioRendersPictureWithSourceAndJpgFallbackImg(): void
    {
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [new BreakpointRatio(new AspectRatio(16, 9))],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
        );

        $expected = '<picture>'
            . '<source type="image/webp"'
            . ' srcset="/img/9/320x180.webp 320w, /img/9/640x360.webp 640w" sizes="auto" width="640" height="360">'
            . '<img src="/img/9/640x360.jpg" sizes="auto" width="640" height="360" alt="A hero" loading="lazy" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testMultipleRatiosRenderPictureWithSourcePerBreakpoint(): void
    {
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [
                new BreakpointRatio(new AspectRatio(16, 9), '(min-width:992px)'),
                new BreakpointRatio(new AspectRatio(4, 3)),
            ],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
        );

        $expected = '<picture>'
            . '<source media="(min-width:992px)" type="image/webp"'
            . ' srcset="/img/9/320x180.webp 320w, /img/9/640x360.webp 640w" sizes="auto" width="640" height="360">'
            . '<source type="image/webp"'
            . ' srcset="/img/9/320x240.webp 320w, /img/9/640x480.webp 640w" sizes="auto" width="640" height="480">'
            . '<img src="/img/9/640x480.jpg" sizes="auto" width="640" height="480" alt="A hero" loading="lazy" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testPriorityDropsLazyAndAddsFetchpriorityAndExplicitSizes(): void
    {
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [new BreakpointRatio(new AspectRatio(16, 9))],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
            class: 'lead',
            priority: true,
        );

        $expected = '<picture>'
            . '<source type="image/webp"'
            . ' srcset="/img/9/320x180.webp 320w, /img/9/640x360.webp 640w" sizes="100vw" width="640" height="360">'
            . '<img src="/img/9/640x360.jpg" sizes="100vw"'
            . ' width="640" height="360" alt="A hero" class="lead"'
            . ' fetchpriority="high" loading="eager" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testFixedHeightTierRendersImgWithFlatPinnedHeightLadder(): void
    {
        // A full-bleed hero tier: width climbs the ladder, height is flat-pinned on every rung. The
        // DPR multiple is applied by the expander upstream, not by the ladder.
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [new BreakpointRatio(media: null, fixedHeight: 600)],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
        );

        $expected = '<picture>'
            . '<source type="image/webp"'
            . ' srcset="/img/9/320x600.webp 320w, /img/9/640x600.webp 640w" sizes="auto" width="640" height="600">'
            . '<img src="/img/9/640x600.jpg" sizes="auto" width="640" height="600" alt="A hero" loading="lazy" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testMixedRatioAndFixedHeightTiersRenderPicture(): void
    {
        // {xs: "16:9", lg: "600px"}: base <img> keeps the 16:9 ladder, the lg <source> pins a flat height.
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [
                new BreakpointRatio(media: '(min-width:992px)', fixedHeight: 600),
                new BreakpointRatio(new AspectRatio(16, 9)),
            ],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
        );

        $expected = '<picture>'
            . '<source media="(min-width:992px)" type="image/webp"'
            . ' srcset="/img/9/320x600.webp 320w, /img/9/640x600.webp 640w" sizes="auto" width="640" height="600">'
            . '<source type="image/webp"'
            . ' srcset="/img/9/320x180.webp 320w, /img/9/640x360.webp 640w" sizes="auto" width="640" height="360">'
            . '<img src="/img/9/640x360.jpg" sizes="auto" width="640" height="360" alt="A hero" loading="lazy" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testResolutionGatedFixedHeightTiersEmitMediaScopedSourcesWithTypeAndJpgFallback(): void
    {
        // Pre-expanded DPR tiers: the gated 2x tier becomes a media-scoped <source> (the 1x <img>
        // cannot satisfy a high-DPR request), the 1x base gets its own <source> too and stays the
        // <img> — but the <img> is always the universal JPEG fallback, never the modern format.
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [
                new BreakpointRatio(media: '(min-resolution:1.5dppx)', fixedHeight: 1200, dpr: 2),
                new BreakpointRatio(media: null, fixedHeight: 600),
            ],
            format: 'avif',
            quality: 50,
            alt: 'A hero',
        );

        $expected = '<picture>'
            . '<source media="(min-resolution:1.5dppx)" type="image/avif"'
            . ' srcset="/img/9/320x1200.avif 320w, /img/9/640x1200.avif 640w" sizes="auto" width="640" height="1200">'
            . '<source type="image/avif"'
            . ' srcset="/img/9/320x600.avif 320w, /img/9/640x600.avif 640w" sizes="auto" width="640" height="600">'
            . '<img src="/img/9/640x600.jpg" sizes="auto" width="640" height="600" alt="A hero" loading="lazy" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testDprCapScalesPrioritySizesOnOpenEndedTiersSoSourceMatchesPreload(): void
    {
        // Same tier set as the preload: the cap-scaled sizes on the open-ended 2x <source> must equal
        // the preload's imagesizes, else preload and <picture> pick different files. The 1x
        // <source> (bounded below 1.5dppx) keeps 100vw; the trailing <img> fallback mirrors the
        // default breakpoint's own sizes (100vw here, since this request is priority) despite having
        // no srcset of its own (single size, no ladder). Cap 3 only reaches densities >= 3.25.
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [
                new BreakpointRatio(media: '(min-resolution:1.5dppx)', fixedHeight: 1200, dpr: 2),
                new BreakpointRatio(media: null, fixedHeight: 600, maxDpr: 1),
            ],
            format: 'avif',
            quality: 50,
            alt: 'A hero',
            priority: true,
            dprCap: 3,
        );

        $html = $this->renderer()->render($request, $this->fakeProcessor());

        self::assertStringContainsString(
            ' sizes="(min-resolution:3.75dppx) 80vw, (min-resolution:3.25dppx) 93vw, 100vw" width="640" height="1200">',
            $html,
        );
        self::assertStringContainsString('<img src="/img/9/640x600.jpg" sizes="100vw" width="640" height="600" alt="A hero"', $html);
    }

    public function testDprCapNeverAffectsLazySizesAuto(): void
    {
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [new BreakpointRatio(new AspectRatio(16, 9))],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
            dprCap: 2,
        );

        self::assertStringContainsString(' sizes="auto" ', $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testTitleIsRenderedEscapedOnImg(): void
    {
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [new BreakpointRatio(new AspectRatio(16, 9))],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
            class: 'lead',
            title: 'Tom & "Jerry"',
        );

        $expected = '<picture>'
            . '<source type="image/webp"'
            . ' srcset="/img/9/320x180.webp 320w, /img/9/640x360.webp 640w" sizes="auto" width="640" height="360">'
            . '<img src="/img/9/640x360.jpg" sizes="auto"'
            . ' width="640" height="360" alt="A hero" class="lead"'
            . ' title="Tom &amp; &quot;Jerry&quot;" loading="lazy" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testEmptyTitleIsOmittedFromImg(): void
    {
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [new BreakpointRatio(new AspectRatio(16, 9))],
            format: 'webp',
            quality: 72,
            alt: 'A hero',
            title: '',
        );

        self::assertStringNotContainsString('title=', $this->renderer()->render($request, $this->fakeProcessor()));
    }

    public function testPassthroughRendersEscapedTitle(): void
    {
        $expected = '<img src="/fileadmin/logo.svg" alt="Vector" class="logo"'
            . ' title="Tom &amp; &quot;Jerry&quot;" loading="lazy" decoding="async">';

        self::assertSame(
            $expected,
            $this->renderer()->renderPassthrough('/fileadmin/logo.svg', 'Vector', 'logo', false, 'Tom & "Jerry"'),
        );
    }

    public function testPassthroughOmitsTitleWhenNullOrEmpty(): void
    {
        $expected = '<img src="/fileadmin/logo.svg" alt="Vector" loading="lazy" decoding="async">';

        self::assertSame($expected, $this->renderer()->renderPassthrough('/fileadmin/logo.svg', 'Vector', null, false));
        self::assertSame($expected, $this->renderer()->renderPassthrough('/fileadmin/logo.svg', 'Vector', null, false, ''));
    }

    public function testEmptyBreakpointsFallsBackToNativeSourceRatioWithoutWarning(): void
    {
        // Defensive: a caller must never hand the renderer an empty breakpoint set, but if it does
        // (e.g. an aspectRatio map that resolved to nothing) we synthesise the native source ratio
        // instead of indexing array_key_last([]) and emitting an "Undefined array key" warning.
        $request = new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [],
            format: 'avif',
            quality: 50,
            alt: 'A hero',
        );

        // No art-direction (a single synthesised tier) -> one <source> plus the single-size JPEG <img> fallback.
        $expected = '<picture>'
            . '<source type="image/avif"'
            . ' srcset="/img/9/320x320.avif 320w, /img/9/640x640.avif 640w" sizes="auto" width="640" height="640">'
            . '<img src="/img/9/640x640.jpg" sizes="auto" width="640" height="640" alt="A hero" loading="lazy" decoding="async">'
            . '</picture>';

        self::assertSame($expected, $this->renderer()->render($request, $this->fakeProcessor()));
    }
}
