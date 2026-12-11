<?php
/**
 * Copyright © Folix. All rights reserved.
 *
 * Adds a <link rel="canonical"> for CMS pages (including the homepage).
 * Magento core only emits canonical for product/category pages (controlled by
 * catalog/seo/*_canonical_tag), so CMS pages have none. This block mirrors the
 * core mechanism (Page\Config::addRemotePageAsset with type "canonical") and is
 * wired into the CMS layout handles only, so it never duplicates catalog ones.
 */

namespace Folix\SeoCanonical\Block;

use Magento\Framework\View\Element\Template;

class Canonical extends Template
{
    /**
     * Runs during layout generation (before head is rendered), so the asset is
     * present when the head block outputs page assets.
     */
    protected function _prepareLayout()
    {
        parent::_prepareLayout();

        // Use the ORIGINAL request path (friendly URL, already 301-normalized).
        // getPathInfo() would return the internal rewritten path (e.g. cms/page/view/page_id/14).
        $request = $this->getRequest();
        $path = method_exists($request, 'getOriginalPathInfo')
            ? $request->getOriginalPathInfo()
            : $request->getPathInfo();

        $base = rtrim($this->_urlBuilder->getBaseUrl(), '/');
        // Empty path -> homepage; otherwise append the normalized request path.
        $canonical = ($path === null || $path === '' || $path === '/') ? $base . '/' : $base . $path;

        // $this->pageConfig is provided by Magento\Framework\View\Element\Template.
        // Fixed asset name -> idempotent; type "canonical" matches Magento core.
        $this->pageConfig->addRemotePageAsset(
            $canonical,
            'canonical',
            ['attributes' => ['rel' => 'canonical']],
            'cms-canonical'
        );

        return $this;
    }

    /**
     * This block only injects a head asset; it renders nothing.
     */
    protected function _toHtml()
    {
        return '';
    }
}
