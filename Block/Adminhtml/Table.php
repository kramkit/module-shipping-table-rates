<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Filesystem\Driver\File;

class Table extends Field
{
    /**
     * Prepare the sample reader for the shipping configuration field.
     *
     * @param Context $context
     * @param File $files
     * @param array $data
     */
    public function __construct(Context $context, private readonly File $files, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /**
     * Append the draft comparison to the native scoped textarea.
     *
     * @param AbstractElement $element
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element)
    {
        $element->setRows(9);
        $this->setData('field_id', $element->getHtmlId());
        $this->setTemplate('KramKit_ShippingTableRates::table.phtml');
        return parent::_getElementHtml($element) . $this->toHtml();
    }

    /**
     * Load the same CSV as the installation guide.
     *
     * @return string
     */
    public function getSample(): string
    {
        $root = $this->files->getParentDirectory($this->files->getParentDirectory(__DIR__));
        return $this->files->fileGetContents($root . '/examples/rates.csv');
    }
}
