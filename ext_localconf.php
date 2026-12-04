<?php

declare(strict_types=1);

use Schliesser\Imaginator\Backend\Form\Element\AspectRatiosElement;
use Schliesser\Imaginator\Lqip\Processing\LqipProcessor;
use Schliesser\Imaginator\Lqip\Processing\LqipTask;
use TYPO3\CMS\Core\Cache\Backend\SimpleFileBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;

defined('TYPO3') or die();

$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry'][1717600100] = [
    'nodeName' => AspectRatiosElement::NODE_NAME,
    'priority' => 40,
    'class' => AspectRatiosElement::class,
];

// Default-on feature toggle gating the editor focus area injected in
// Configuration/TCA/Overrides/sys_file_reference.php. Runs before TCA is loaded; an admin value set
// in SYS/features (settings.php) is loaded earlier and survives the ??=. Disable with `false`.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['features']['imaginator.focusArea'] ??= true;

// Placeholders (LQIP) are stored as processed files of the image (`Imaginator.Lqip`, a small .txt in
// _processed_): derived data of a file version with the FAL lifecycle, surviving cache flushes and
// deployments.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['fal']['processingTaskTypes'][LqipTask::TYPE] = LqipTask::class;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['fal']['processors']['ImaginatorLqipProcessor'] = [
    'className' => LqipProcessor::class,
];

// Read-through cache in front of the stored placeholders: one tiny string per file version, keyed by
// the file's content SHA-1, so entries never go stale. Saves the processed-file lookup on warm renders
// (and a round-trip per image on remote storages); a flush only costs that lookup again, never a
// decode. Override via $GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['imaginator_lqip'].
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['imaginator_lqip'] ??= [];
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['imaginator_lqip']['frontend'] ??= VariableFrontend::class;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['imaginator_lqip']['backend'] ??= SimpleFileBackend::class;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['imaginator_lqip']['groups'] ??= ['system'];
