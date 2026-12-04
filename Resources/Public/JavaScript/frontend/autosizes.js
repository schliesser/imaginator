/*!
 * sizes="auto" polyfill for browsers without native support (Safari/iOS as of 2026).
 *
 * Forked from Shopify/autosizes v1.0.0 (MIT), source:
 * https://github.com/Shopify/autosizes (src/autosizes.js)
 *
 * Imaginator always wraps its modern-format candidate in <picture><source sizes="auto">, never a
 * bare <img sizes="auto"> (see PictureRenderer) — the upstream script only ever looks at <img>
 * elements, so it silently did nothing for a <picture>'s <source>s (imaginator#25 regression: a
 * single-ratio image used to render as a bare <img>, which this polyfill *did* reach). A <source>
 * has no rendering box of its own, so its displayed width is read from the <picture>'s <img> child
 * instead, and "prevent load" removes the <source>'s srcset (a <source> inside <picture> never has
 * a plain src) so the browser cannot lock in an oversized candidate before FCP.
 *
 * Not re-vendor-from-upstream-able any more: review by hand when touching it.
 */
(function () {
  // Check if the browser already supports sizes="auto"
  // We're using UA sniffing here, as there's no way to detect browser
  // support without a forced layout, which would make things slower for everyone.
  const polyfillAutoSizes = () => {
    // Avoid polyfilling if the browser is too old and doesn't support performance observer and paint timing
    if (
      !('PerformanceObserver' in window) ||
      !PerformanceObserver.supportedEntryTypes.includes('paint')
    ) {
      return false;
    }

    const userAgent = navigator.userAgent;
    const chromeMatch = userAgent.match(/Chrome\/(\d+)/);

    if (!chromeMatch) {
      return true;
    }

    const chromeVersion = parseInt(chromeMatch[1], 10);
    return chromeVersion < 126;
  };

  if (!polyfillAutoSizes()) {
    return;
  }

  const prefix = 'data-auto-sizes-';
  let didFirstContentfulPaintRun = false;

  function getSizesValueFromElement(elem) {
    const width = elem ? Math.round(elem.getBoundingClientRect().width) : 0;
    if (width <= 0) {
      return null;
    }
    // Set the sizes attribute to the computed width in pixels
    return `${width}px`;
  }

  // A <source> renders nothing itself; its effective display width is whatever the enclosing
  // <picture>'s <img> ends up laid out at, so that <img> is what every measurement below uses.
  // For a plain <img> (no <picture> wrapper) the element is its own reference.
  function referenceElementFor(el) {
    if (el.tagName !== 'SOURCE') {
      return el;
    }
    const picture = el.parentElement;
    return picture && picture.tagName === 'PICTURE' ? picture.querySelector('img') : null;
  }

  function calculateAndSetSizes(el) {
    const reference = referenceElementFor(el);
    let sizes = getSizesValueFromElement(reference);
    if (!sizes) {
      // If we get no width for the image, use the parent's width
      sizes = getSizesValueFromElement((reference || el).parentElement);
    }
    if (sizes) {
      el.setAttribute('sizes', sizes);
    }
  }

  function isEligible(el) {
    // Only process elements with sizes attribute starting with "auto", whose displaying <img>
    // (itself for a bare <img>, the <picture> sibling for a <source>) is lazy and not already loaded.
    if (!(el.getAttribute('sizes') || '').trim().startsWith('auto')) {
      return false;
    }
    const reference = referenceElementFor(el);
    if (!reference || reference.getAttribute('loading') !== 'lazy') {
      return false;
    }
    return !reference.complete;
  }

  // Store the original srcset (plus src, for a bare <img>) and remove it to prevent loading before
  // we've calculated the sizes attribute.
  function preventNonAutoImageLoad(elements) {
    for (const el of elements) {
      if (!isEligible(el)) {
        continue;
      }
      const attributes = el.tagName === 'SOURCE' ? ['srcset'] : ['src', 'srcset'];
      if (!didFirstContentfulPaintRun) {
        for (const attribute of attributes) {
          if (el.hasAttribute(attribute)) {
            // Store original src and srcset
            el.setAttribute(`${prefix}${attribute}`, el.getAttribute(attribute));
            // Remove src and srcset to prevent loading
            el.removeAttribute(attribute);
          }
        }
      } else {
        // Calculate sizes without removing src and srcset
        calculateAndSetSizes(el);
      }
    }
  }

  // Set the sizes attribute to the computed width in pixels and restore the original srcset/src.
  function restoreImageAttributes() {
    const elements = document.querySelectorAll(
      `img[${prefix}src], img[${prefix}srcset], source[${prefix}srcset]`,
    );

    for (const el of elements) {
      calculateAndSetSizes(el);

      for (const attribute of ['src', 'srcset']) {
        const tempAttribute = `${prefix}${attribute}`;
        if (el.hasAttribute(tempAttribute)) {
          el.setAttribute(attribute, el.getAttribute(tempAttribute));
          el.removeAttribute(tempAttribute);
        }
      }
    }
  }

  /** Every <img sizes="auto"> plus every <picture>'s direct <source sizes="auto"> children. */
  const CANDIDATE_SELECTOR = 'img[sizes^="auto"], picture > source[sizes^="auto"]';

  function collectCandidates(root) {
    const candidates = [];
    if (root.matches && root.matches(CANDIDATE_SELECTOR)) {
      candidates.push(root);
    }
    if (root.querySelectorAll) {
      candidates.push(...root.querySelectorAll(CANDIDATE_SELECTOR));
    }
    return candidates;
  }

  // Set up mutation observer to detect new images (and sources, and loading-attribute flips)
  const observer = new MutationObserver((mutations) => {
    const newElements = [];

    for (const mutation of mutations) {
      if (mutation.type === 'childList') {
        for (const node of mutation.addedNodes) {
          if (node.nodeType === Node.ELEMENT_NODE) {
            newElements.push(...collectCandidates(node));
          }
        }
      }
      // Check for attribute changes on img/source. A loading/src flip on an <img> can change
      // whether its sibling <source>s are now eligible too, so re-collect the whole <picture>.
      else if (
        mutation.type === 'attributes' &&
        (mutation.target.nodeName === 'IMG' || mutation.target.nodeName === 'SOURCE')
      ) {
        const picture = mutation.target.closest ? mutation.target.closest('picture') : null;
        newElements.push(...(picture ? collectCandidates(picture) : [mutation.target]));
      }
    }

    if (newElements.length > 0) {
      preventNonAutoImageLoad(newElements);
    }
  });

  // Start observing the document
  observer.observe(document.documentElement, {
    childList: true,
    subtree: true,
    attributes: true,
    attributeFilter: ['sizes', 'loading'],
  });

  // Prevent the load of any existing images/sources when the polyfill loads.
  preventNonAutoImageLoad(collectCandidates(document.documentElement));

  new PerformanceObserver((entries, observer) => {
    entries.getEntriesByName('first-contentful-paint').forEach(() => {
      didFirstContentfulPaintRun = true;
      setTimeout(restoreImageAttributes, 0);
      observer.disconnect();
    });
  }).observe({ type: 'paint', buffered: true });
})();
