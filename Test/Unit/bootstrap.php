<?php

declare(strict_types=1);

/**
 * Unit-test bootstrap without a Magento installation: Composer's autoloader, plus Magento's own
 * on-the-fly generator for the *Factory and extension-attribute classes that setup:di:compile
 * would otherwise generate. The tests mock those classes, so they have to exist.
 */

use Magento\Framework\Code\Generator\Io;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\TestFramework\Unit\Autoloader\ExtensionAttributesGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\ExtensionAttributesInterfaceGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\FactoryGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\GeneratedClassesAutoloader;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$autoloader = new GeneratedClassesAutoloader(
    [
        new ExtensionAttributesGenerator(),
        new ExtensionAttributesInterfaceGenerator(),
        new FactoryGenerator(),
    ],
    new Io(new File(), sys_get_temp_dir() . '/banksync-unit-generated'),
);
spl_autoload_register($autoloader->load(...));
