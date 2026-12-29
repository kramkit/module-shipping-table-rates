<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Controller\Adminhtml\Workspace;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ShippingTableRates::view';

    /**
     * @param Action\Context $context
     * @param PageFactory $pages
     */
    public function __construct(Action\Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    /**
     * Open the store view rate workspace.
     */
    public function execute()
    {
        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Shipping Rates'));
        return $page;
    }
}
