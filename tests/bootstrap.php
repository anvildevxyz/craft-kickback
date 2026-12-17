<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// On Craft 6 the legacy craft\* classes (craft\base\Element, ...) are
// class_alias()es that craftcms/yii2-adapter registers when the app boots.
// These tests never boot the app, so register them here.
if (class_exists(\CraftCms\Yii2Adapter\ClassAliases::class)) {
    (new \CraftCms\Yii2Adapter\ClassAliases())->register();
}
