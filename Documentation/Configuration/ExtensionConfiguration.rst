..  include:: /Includes.rst.txt

..  _configuration-settings:

=======================
Extension Configuration
=======================

All settings below are read from the instance-wide Extension Configuration. The
external-provider keys (``processor*``) are shared by every offloaded processor
and documented with the :ref:`processors <configuration-processors>`.

Settings
========

..  confval:: processor
    :name: conf-processor
    :type: string
    :default: ``local:async``

    Image processor: ``local:async`` (signed endpoint middleware),
    ``local:sync`` (static ``srcset``, no middleware), ``imgproxy`` or
    ``imagor`` (offloaded). See :ref:`configuration-processors`.

..  confval:: maxDimension
    :name: conf-maxdimension
    :type: integer
    :default: ``3840``

    Largest image dimension in pixels. The width ladder is capped to this value.

..  confval:: dprCap
    :name: conf-dpr-cap
    :type: integer
    :default: ``3``

    Highest device pixel ratio imaginator serves for:

    *   a :ref:`fixed-height tier <usage-fixed-height>` ships a
        ``min-resolution`` ``<source>`` per step up to the cap. ``3`` emits
        1×/2×/3× tiers; ``2`` drops the 3× tier; ``1`` disables per-DPR sources
        (single 1× height);
    *   a :ref:`priority image <usage-priority>` scales its explicit ``sizes``
        on denser screens so the **width** is also picked as if at the cap;
    *   a breakpoint tier's ladder stops at the first rung at or above
        *next breakpoint × cap*, since no device in the tier needs wider.

    ..  note::
        Replaces the deprecated ``fixedHeightDprCap``. If that setting is still
        present, it takes precedence over ``dprCap`` and triggers a deprecation
        notice; it will be removed in imaginator 2.0.

..  confval:: ladder
    :name: conf-ladder
    :type: string
    :default: ``320,420,560,740,980,1300,1720,2000,2560,3200,3840``

    Width-ladder rungs (comma-separated px). An arbitrary requested width is
    quantized **up** to the nearest rung, which bounds the number of processed
    files and the set of signable URLs. The default ladder covers everything
    from small phones up to 4K (UHD) displays.

..  confval:: breakpoints
    :name: conf-breakpoints
    :type: string
    :default: ``xs:0,sm:576,md:768,lg:992,xl:1200``

    Design-system breakpoints (``alias:min-width`` px) used to resolve a
    per-breakpoint aspect-ratio map. ``xs:0`` is the base ratio.

..  confval:: format
    :name: conf-format
    :type: string
    :default: ``avif``

    The modern :html:`<source>` format (``avif`` or ``webp``). Every rendered
    :html:`<picture>` additionally ships a universal JPEG :html:`<img>`
    fallback (see :confval:`quality.jpg <conf-quality-jpg>`) for browsers
    without AVIF/WebP support — ``format`` only selects the :html:`<source>`,
    never the :html:`<img>`. Unlike the :html:`<source>`, the fallback
    :html:`<img>` is a single largest-rung JPEG, not a laddered ``srcset``:
    that path is only hit by browsers lacking AVIF/WebP/`<picture>` support,
    so a full ladder would just multiply materialized variants for a
    fallback that rarely gets requested.

..  confval:: quality.avif
    :name: conf-quality-avif
    :type: integer
    :default: ``50``

    AVIF quality. AVIF's scale sits lower than JPEG / WebP for the same
    perceived quality.

..  confval:: quality.webp
    :name: conf-quality-webp
    :type: integer
    :default: ``72``

    WebP quality.

..  confval:: quality.jpg
    :name: conf-quality-jpg
    :type: integer
    :default: ``80``

    JPEG quality for the universal :html:`<img>` fallback (see
    :confval:`format <conf-format>`).

..  confval:: lqip
    :name: conf-lqip
    :type: string
    :default: ``thumbhash``

    Low-quality image placeholder. One of ``thumbhash``, ``dominant-color`` or
    ``none``. See :ref:`configuration-csp`.

    *   ``thumbhash``: a blurred preview, inlined as a ~200 byte WebP data URI.
        Requires PHP GD with WebP support; without it, images get no placeholder
        and a warning is logged (there is no fallback to a larger format).
    *   ``dominant-color``: a solid background color (needs PHP GD).

    The placeholder is computed once per file version and stored as a small
    processed file of the image (task type ``Imaginator.Lqip``, a ``.txt`` in
    ``_processed_``). It survives cache flushes and deployments, is regenerated
    when the original changes and is deleted with it. The ``imaginator_lqip``
    cache sits in front of it, so a warm render is one cache read per image; a
    flushed cache only costs one processed-file lookup per image, never a new
    decode. "Remove processed files" (Install Tool) or
    ``typo3 cleanup:localprocessedfiles`` removes placeholders like every
    other derivative; they are regenerated on the next view.

    If a placeholder cannot be generated (image processing failed, no WebP
    support, the processing folder is not writable), nothing is stored: the
    image renders without one, and generation is retried after about an hour,
    or at once after a cache flush.

    *   Images with transparent pixels get no placeholder, since it would shine
        through them. Detection runs on a 100 px derivative, so tiny transparent
        details of a large image (thin rounded screenshot corners) can be
        missed. JPEGs are never checked.
    *   Editors can switch the placeholder off per file: **Disable image
        placeholder** in the file's metadata (applies to every language). Pages
        already in the page cache show the change once they are rendered again.
    *   The derivative is made by TYPO3's image processing, so every format the
        configured processor can read (e.g. TIFF) gets a placeholder.
    *   With image processing disabled (e.g. pure imgproxy setups), originals are
        decoded directly, but only up to ~16.8 megapixels. Larger images get no
        placeholder.

..  confval:: excludeExtensions
    :name: conf-excludeextensions
    :type: string
    :default: ``svg,ai,eps,gif``

    File extensions served verbatim as a plain :html:`<img>`, never processed
    (vector / animated formats that carry no meaningful width ladder).

..  confval:: processorBaseUrl
    :name: conf-processorbaseurl
    :type: string
    :default: (empty)

    External providers only: base URL of the provider endpoint (e.g.
    ``https://imgproxy.example``). See :ref:`configuration-imgproxy` and
    :ref:`configuration-imagor`.

..  confval:: processorSignKey
    :name: conf-processorsignkey
    :type: string
    :default: (empty)

    External providers only: HMAC **key**. Encoding is provider-specific —
    imgproxy expects a hex-encoded key, imagor the plain ``IMAGOR_SECRET``
    string. Empty → unsigned URLs (``insecure`` / ``unsafe``, dev only).

..  confval:: processorSalt
    :name: conf-processorsalt
    :type: string
    :default: (empty)

    imgproxy only: HMAC **salt** (hex). imagor's scheme has no salt — leave
    empty there.

..  confval:: processorSourceBaseUrl
    :name: conf-processorsourcebaseurl
    :type: string
    :default: (empty)

    External providers only: origin prefix prepended to the source path. Leave
    empty when the provider resolves relative paths itself (imgproxy:
    ``IMGPROXY_BASE_URL``; imagor: ``HTTP_LOADER_BASE_URL`` /
    ``HTTP_LOADER_DEFAULT_SCHEME`` + allowed sources).

..  confval:: processorOptions
    :name: conf-processoroptions
    :type: array of string
    :default: (empty)

    Provider-specific extras passed through to the URL builder (e.g. a
    Cloudflare account hash). Not in the backend form — set it in
    :file:`config/system/settings.php` under
    :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['imaginator']['processorOptions']`.
    Builders consume what they need and ignore the rest; see
    :ref:`extend-custom-processor`.

    This map only feeds builders registered **without** ``extensionKey``. A
    provider shipped as its own extension declares
    :php:`#[AsImaginatorProcessor('my-cdn', extensionKey: 'my_cdn')]` and keeps
    its options in its **own** Extension Configuration namespace instead —
    with its own :file:`ext_conf_template.txt` and backend form.

..  _configuration-signing:

Signing
=======

The signing secret is derived from the global :php:`encryptionKey`. When the
encryption key changes, flush the frontend caches. Re-rendered HTML then
carries URLs signed with the new key.
