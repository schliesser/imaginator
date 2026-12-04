<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

/**
 * The placeholder could not be determined right now (processing failed, the environment cannot
 * encode it, a concurrent request got in the way). Unlike "no placeholder" (a null result, e.g. for
 * transparent images), this is not an answer: it is never stored as a processed file, only held in
 * the cache for about an hour ({@see CachingLqipGenerator}), and then retried.
 */
final class LqipUnavailable extends \RuntimeException {}
