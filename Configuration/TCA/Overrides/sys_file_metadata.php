<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

defined('TYPO3') or die();

// Per-file switch for the low-quality placeholder (issue #20): for transparent details the automatic
// detection misses, or when the blurred preview simply looks bad. Excluded from translation, so it
// applies to every language of the file. The stored placeholder is kept; switching it back on needs
// no regeneration.
ExtensionManagementUtility::addTCAcolumns('sys_file_metadata', [
    'imaginator_lqip_disabled' => [
        'exclude' => true,
        'label' => 'LLL:EXT:imaginator/Resources/Private/Language/locallang_db.xlf:sys_file_metadata.imaginator_lqip_disabled',
        'description' => 'LLL:EXT:imaginator/Resources/Private/Language/locallang_db.xlf:sys_file_metadata.imaginator_lqip_disabled.description',
        'l10n_mode' => 'exclude',
        'config' => [
            'type' => 'check',
            'renderType' => 'checkboxToggle',
            'default' => 0,
        ],
    ],
]);
ExtensionManagementUtility::addToAllTCAtypes('sys_file_metadata', 'imaginator_lqip_disabled', '', 'after:alternative');
