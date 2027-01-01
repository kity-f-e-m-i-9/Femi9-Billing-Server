<?php
/**
 * Resolves a territory_partners.photo filename to the relative <img src> URL
 * a page should use, checking where the file actually sits on disk.
 *
 * TP photos used to be saved to each login's OWN folder (company/tp_photo/
 * or super-stockist/tp_photo/) even though both write the same shared
 * territory_partners.photo column — so a TP onboarded via one login 404'd
 * everywhere else. Both action files now save new uploads to one shared
 * folder (billing/tp_photo/, a sibling of company/ and super-stockist/ —
 * NOT shared/tp_photo, since shared/.htaccess denies all direct web access
 * to that whole directory). This resolver covers every existing photo,
 * wherever it still physically sits, without requiring a one-time file
 * copy first: new shared folder checked first, then the calling page's own
 * (legacy) folder, then the other login's (legacy) folder.
 */
if (!function_exists('resolveTpPhotoUrl')) {
    function resolveTpPhotoUrl(string $filename, string $callerDir): string {
        if ($filename === '') return '';
        $billingRoot = dirname($callerDir);
        $callerName  = basename($callerDir);
        $otherName   = $callerName === 'company' ? 'super-stockist' : 'company';

        if (is_file($billingRoot . '/tp_photo/' . $filename)) {
            return '../tp_photo/' . $filename;
        }
        if (is_file($callerDir . '/tp_photo/' . $filename)) {
            return 'tp_photo/' . $filename;
        }
        if (is_file($billingRoot . '/' . $otherName . '/tp_photo/' . $filename)) {
            return '../' . $otherName . '/tp_photo/' . $filename;
        }
        // Not found anywhere yet — point at the new shared location anyway,
        // so the URL is at least consistent with where future uploads land.
        return '../tp_photo/' . $filename;
    }
}
