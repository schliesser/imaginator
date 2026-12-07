..  include:: /Includes.rst.txt

..  _changelog:

=========
Changelog
=========

All notable changes to this extension. Versions follow
`Semantic Versioning <https://semver.org/>`__, see
:ref:`installation-versioning`.

..  _changelog-1-1-0:

1.1.0
=====

Changed
-------

*   All backend fields of the extension are now **exclude fields**
    (:php:`'exclude' => true`), so integrators can grant or withhold each one
    per backend user group:

    *   ``tt_content.aspect_ratio`` (:ref:`aspect-ratio field <editor>`)
    *   ``sys_file_reference.imaginator_priority``
        (:ref:`LCP priority toggle <usage-priority-override>`)
    *   ``sys_file_metadata.imaginator_lqip_disabled``
        (disable the :confval:`placeholder <conf-lqip>` for the image)

..  important::
    **Upgrade note:** after upgrading, non-admin editors no longer see the
    *Aspect ratios* field. Allow ``tt_content:aspect_ratio`` under
    :guilabel:`Access Lists > Allowed excludefields` in the relevant backend
    user groups. Allow ``sys_file_reference:imaginator_priority`` and
    ``sys_file_metadata:imaginator_lqip_disabled`` there as well wherever
    editors should use those new fields.
