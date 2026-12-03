<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Rendering;

use PHPUnit\Framework\TestCase;
use Schliesser\Imaginator\Dto\AspectRatio;
use Schliesser\Imaginator\Dto\Breakpoint;
use Schliesser\Imaginator\Dto\BreakpointRatio;
use Schliesser\Imaginator\Dto\ImageRenderRequest;
use Schliesser\Imaginator\Dto\ImageVariant;
use Schliesser\Imaginator\Dto\ProcessedImage;
use Schliesser\Imaginator\Imaging\ImageProcessorInterface;
use Schliesser\Imaginator\Ladder\LadderFactory;
use Schliesser\Imaginator\Rendering\PictureRenderer;
use Schliesser\Imaginator\Service\DprTierExpander;
use Schliesser\Imaginator\Service\RatioMapResolver;

final class PictureRendererPreloadTest extends TestCase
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
                return sprintf('/url/%s/%dx%d', $variant->format, $variant->width, $variant->height);
            }

            public function isOffloaded(): bool
            {
                return false;
            }

            public function materialize(ImageVariant $variant): ProcessedImage
            {
                throw new \LogicException('not used', 1717600600);
            }
        };
    }

    private function request(bool $priority): ImageRenderRequest
    {
        return new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: [new BreakpointRatio(new AspectRatio(16, 9))],
            format: 'avif',
            quality: 50,
            alt: 'A hero',
            priority: $priority,
        );
    }

    public function testPriorityImageGetsOnePreloadLinkInTheOutputFormat(): void
    {
        $links = $this->renderer()->preloadLinks($this->request(true), $this->fakeProcessor());

        self::assertSame(
            [
                '<link rel="preload" as="image"'
                . ' imagesrcset="/url/avif/320x180 320w, /url/avif/640x360 640w"'
                . ' imagesizes="100vw" type="image/avif" fetchpriority="high">',
            ],
            $links
        );
    }

    public function testNonPriorityImageGetsNoPreloadLink(): void
    {
        self::assertSame([], $this->renderer()->preloadLinks($this->request(false), $this->fakeProcessor()));
    }

    public function testResolutionGatedHeroPreloadsEveryBandWithExclusiveResolutionRanges(): void
    {
        // Preload links are not first-match-wins like <source>s: every matching link is fetched. So
        // the 2x band and the 1x base each get a preload, split at 1.5dppx so exactly one matches.
        $request = $this->heroRequest([
            new BreakpointRatio(media: '(min-resolution:1.5dppx)', fixedHeight: 1200, dpr: 2),
            new BreakpointRatio(media: null, fixedHeight: 600, maxDpr: 1),
        ]);

        self::assertSame(
            [
                '<link rel="preload" as="image"'
                . ' imagesrcset="/url/avif/320x1200 320w, /url/avif/640x1200 640w"'
                . ' imagesizes="100vw" type="image/avif" fetchpriority="high" media="(min-resolution:1.5dppx)">',
                '<link rel="preload" as="image"'
                . ' imagesrcset="/url/avif/320x600 320w, /url/avif/640x600 640w"'
                . ' imagesizes="100vw" type="image/avif" fetchpriority="high" media="(max-resolution:1.49dppx)">',
            ],
            $this->renderer()->preloadLinks($request, $this->fakeProcessor()),
        );
    }

    public function testBreakpointHeroPreloadMediaAreMutuallyExclusive(): void
    {
        // The issue #19 setup: a fixed-height hero per breakpoint, DPR cap 2. Each link is bounded
        // above by the next breakpoint and split into 1x / high-DPR bands, base tier included.
        $tiers = (new DprTierExpander())->expand(
            (new RatioMapResolver())->fromMap(
                ['xs' => '640px', 'sm' => '480px', 'md' => '420px', 'lg' => '520px'],
                [new Breakpoint('xs', 0), new Breakpoint('sm', 576), new Breakpoint('md', 960), new Breakpoint('lg', 1200)],
            ),
            2,
            true,
        );

        self::assertSame(
            [
                '(min-width:1200px) and (min-resolution:1.5dppx)',
                '(min-width:1200px) and (max-resolution:1.49dppx)',
                '(min-width:960px) and (max-width:1199.98px) and (min-resolution:1.5dppx)',
                '(min-width:960px) and (max-width:1199.98px) and (max-resolution:1.49dppx)',
                '(min-width:576px) and (max-width:959.98px) and (min-resolution:1.5dppx)',
                '(min-width:576px) and (max-width:959.98px) and (max-resolution:1.49dppx)',
                '(max-width:575.98px) and (min-resolution:1.5dppx)',
                '(max-width:575.98px) and (max-resolution:1.49dppx)',
            ],
            $this->mediaOf($this->renderer()->preloadLinks($this->heroRequest($tiers), $this->fakeProcessor())),
        );
    }

    public function testMiddleDprBandIsBoundedOnBothSides(): void
    {
        $tiers = (new DprTierExpander())->expand([new BreakpointRatio(media: null, fixedHeight: 600)], 3, true);

        self::assertSame(
            [
                '(min-resolution:2.5dppx)',
                '(min-resolution:1.5dppx) and (max-resolution:2.49dppx)',
                '(max-resolution:1.49dppx)',
            ],
            $this->mediaOf($this->renderer()->preloadLinks($this->heroRequest($tiers), $this->fakeProcessor())),
        );
    }

    public function testRatioOnlyTiersGetExclusiveViewportRanges(): void
    {
        // Without an upper bound the media-null base preload would match on desktop too, next to
        // the (min-width) one — two downloads. The base is bounded below the next breakpoint.
        $tiers = (new RatioMapResolver())->fromMap(
            ['xs' => '1:1', 'lg' => '16:9'],
            [new Breakpoint('xs', 0), new Breakpoint('lg', 992)],
        );

        self::assertSame(
            ['(min-width:992px)', '(max-width:991.98px)'],
            $this->mediaOf($this->renderer()->preloadLinks($this->heroRequest($tiers), $this->fakeProcessor())),
        );
    }

    public function testDprCapScalesImagesizesOnTheOpenEndedBandOnly(): void
    {
        // With cap 2 a 3x phone would otherwise pick its width at 3x. The open-ended top band gets
        // resolution-conditioned sizes (cap / band start) so the effective density stays ~2; the 1x
        // band can never see such densities and keeps plain 100vw.
        $tiers = (new DprTierExpander())->expand([new BreakpointRatio(media: null, fixedHeight: 600)], 2, true);

        $links = $this->renderer()->preloadLinks($this->heroRequest($tiers, dprCap: 2), $this->fakeProcessor());

        self::assertSame(
            [
                '(min-resolution:3.75dppx) 54vw, (min-resolution:3.25dppx) 62vw,'
                . ' (min-resolution:2.75dppx) 73vw, (min-resolution:2.25dppx) 89vw, 100vw',
                '100vw',
            ],
            array_map(static fn(string $l): string => preg_match('/ imagesizes="([^"]*)"/', $l, $m) === 1 ? $m[1] : '', $links),
        );
    }

    public function testTierLaddersStopAtTheirViewportCeilingTimesDpr(): void
    {
        // Issue #19 mobile tier: below 576px at cap 2 no device needs more than 576 * 2 = 1152px,
        // so the 2x band stops at the first rung >= 1152 (1300) instead of running to 3000; the 1x
        // band stops at 576 * 1.5 = 864 -> 980. The open-ended desktop tier is not capped.
        $renderer = new PictureRenderer(new LadderFactory([560, 740, 980, 1300, 1720, 2000, 2400, 3000], 3840));
        $tiers = (new DprTierExpander())->expand(
            (new RatioMapResolver())->fromMap(
                ['xs' => '640px', 'sm' => '480px'],
                [new Breakpoint('xs', 0), new Breakpoint('sm', 576)],
            ),
            2,
            true,
        );

        $links = $renderer->preloadLinks($this->heroRequest($tiers, dprCap: 2), $this->fakeProcessor());

        self::assertSame(
            [
                '(min-width:576px) and (min-resolution:1.5dppx)' => '980,1300,1720,2000,2400,3000',
                '(min-width:576px) and (max-resolution:1.49dppx)' => '560,740,980,1300,1720,2000,2400,3000',
                '(max-width:575.98px) and (min-resolution:1.5dppx)' => '560,740,980,1300',
                '(max-width:575.98px) and (max-resolution:1.49dppx)' => '560,740,980',
            ],
            array_combine(
                array_map(static fn(?string $media): string => (string) $media, $this->mediaOf($links)),
                array_map(
                    static fn(string $l): string => preg_match_all('/ (\d+)w/', $l, $m) > 0 ? implode(',', $m[1]) : '',
                    $links,
                ),
            ),
        );
    }

    public function testScaledSizesNeverHoldTheDensityBelowTheCap(): void
    {
        // Each band's slot is rounded UP (ceil), so at the band start the effective density
        // (slot% x band start) is never below the cap: a device must not get a softer image than
        // the cap promises. round() would give 53vw at 3.75dppx / cap 2 = 1.99.
        foreach ([1, 2, 3] as $cap) {
            $tiers = (new DprTierExpander())->expand([new BreakpointRatio(new AspectRatio(16, 9))], $cap, true);
            $link = $this->renderer()->preloadLinks($this->heroRequest($tiers, dprCap: $cap), $this->fakeProcessor())[0];
            preg_match_all('/\(min-resolution:([\d.]+)dppx\) (\d+)vw/', $link, $bands, PREG_SET_ORDER);

            self::assertNotEmpty($bands, 'cap ' . $cap . ' emits scaled bands');
            foreach ($bands as [, $bandStart, $percent]) {
                self::assertGreaterThanOrEqual($cap, (int) $percent / 100 * (float) $bandStart, 'cap ' . $cap . ' at ' . $bandStart . 'dppx');
            }
        }
    }

    /** @param BreakpointRatio[] $tiers */
    private function heroRequest(array $tiers, int $dprCap = 0): ImageRenderRequest
    {
        return new ImageRenderRequest(
            isReference: false,
            uid: 9,
            sourceWidth: 4000,
            sourceHeight: 4000,
            cropVariant: 'default',
            breakpoints: $tiers,
            format: 'avif',
            quality: 50,
            alt: 'A hero',
            priority: true,
            dprCap: $dprCap,
        );
    }

    /**
     * @param string[] $links
     * @return list<string|null>
     */
    private function mediaOf(array $links): array
    {
        return array_values(array_map(
            static fn(string $link): ?string => preg_match('/ media="([^"]*)"/', $link, $m) === 1 ? $m[1] : null,
            $links,
        ));
    }
}
