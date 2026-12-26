<?php

declare(strict_types=1);
namespace verbb\giftvoucher\web\twig;

use craft\helpers\UrlHelper;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class CpExtensions extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('giftVoucherSiteMenu', [$this, 'giftVoucherSiteMenu']),
        ];
    }

    public function giftVoucherSiteMenu(array $siteMenu, array $enabledSiteIds, string $path): array
    {
        // step through
        $this->updateUrlsRecursive(
            $siteMenu,
            $path,
            $enabledSiteIds,
            // set the correct URL
            function(string $url, string $path) {
                $parsedUrl = parse_url($url);
                parse_str($parsedUrl['query'], $parsedQuery);
                $site = $parsedQuery['site'];

                // The voucher routes end with the site handle. Craft's helper puts the path in the right part of the URL, which is the query string when `omitScriptNameInUrls` and `usePathInfo` are both off.
                return UrlHelper::cpUrl($path . '/' . $site, ['site' => $site]);
            },
            // set the status
            function(int|null $siteId, array $enabledSiteIds) {
                if ($siteId === null) {
                    return;
                }

                if (in_array($siteId, $enabledSiteIds)) {
                    return 'enabled';
                }

                return 'disabled';
            },
        );

        return $siteMenu;
    }

    private function updateUrlsRecursive(array &$array, string $path, array $enabledSiteIds, callable $urlCallback, callable $statusCallback): void
    {
        foreach ($array as $key => &$value) {
            if (is_array($value)) {
                $this->updateUrlsRecursive($value, $path, $enabledSiteIds, $urlCallback, $statusCallback);
            } elseif ($key === 'url') {
                $value = $urlCallback($value, $path);
            } elseif ($key === 'status') {
                $siteId = null;

                if (isset($array['attributes']['data']['site-id'])) {
                    $siteId = $array['attributes']['data']['site-id'];
                }

                $value = $statusCallback($siteId, $enabledSiteIds);
            }
        }
    }
}
