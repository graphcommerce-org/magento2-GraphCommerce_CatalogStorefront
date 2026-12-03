<?php
declare(strict_types=1);

namespace GraphCommerce\CatalogStorefront\Plugin\DataExporter;

use Magento\CatalogDataExporter\Model\Provider\Product\MediaGallery\DefaultFormatter;

/**
 * Keeps a gallery entry without a label at null, where the formatter writes an
 * empty string: GraphQL answers the product name for null and the empty string
 * for an empty label.
 */
class MediaGalleryLabel
{
    public function afterFormat(DefaultFormatter $subject, array $result, array $row): array
    {
        if ($row['label'] === null) {
            $result['media_gallery']['label'] = null;
        }

        return $result;
    }
}
