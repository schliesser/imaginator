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

    /** @param BreakpointRatio[] $tiers */
    private function heroRequest(array $tiers): ImageRenderRequest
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
