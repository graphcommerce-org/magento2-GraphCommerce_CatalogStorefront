<?php
declare(strict_types=1);

namespace GraphCommerce\CatalogStorefront\Test\Unit\Plugin\DataExporter;

use GraphCommerce\CatalogStorefront\Plugin\DataExporter\MediaGalleryLabel;
use Magento\CatalogDataExporter\Model\Provider\Product\MediaGallery\DefaultFormatter;
use PHPUnit\Framework\TestCase;

class MediaGalleryLabelTest extends TestCase
{
    public function testAMissingLabelStaysNullAndAnEmptyLabelStaysEmpty(): void
    {
        $plugin = new MediaGalleryLabel();
        $formatter = $this->createStub(DefaultFormatter::class);
        $formatted = ['media_gallery' => ['label' => '']];

        self::assertNull($plugin->afterFormat($formatter, $formatted, ['label' => null])['media_gallery']['label']);
        self::assertSame('', $plugin->afterFormat($formatter, $formatted, ['label' => ''])['media_gallery']['label']);
    }
}
