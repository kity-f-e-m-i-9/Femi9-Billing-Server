<?php
// Re-encodes an uploaded KYC document image (PAN card etc.) as a compressed
// JPEG before storing it. PDFs are left untouched by the caller — this only
// handles JPEG/PNG/WEBP/GIF.
//
// 2026-12-07 fix: the original version kept the image at its full native
// pixel dimensions (quality-only compression) AND allocated a full second
// same-size canvas just to flatten onto white — two full-resolution buffers
// alive at once. A modern phone photo (12-108MP) needs well over this
// server's memory_limit just for ONE such buffer, let alone two, fataling
// with "Allowed memory size exhausted" -> HTTP 500 for whichever TP/CP's
// phone happened to shoot a high-enough-resolution photo (confirmed by
// reproducing it directly against a synthetic 8000x6000 JPEG). A KYC
// document only needs to stay legible, not retain a phone camera's full
// native resolution, so this now caps the long side at $maxDim and reuses
// that single (smaller) canvas as the flatten-onto-white target too, instead
// of a second full-size one.
function compressKycImage(string $tmpPath, string $destPath): bool {
    $info = @getimagesize($tmpPath);
    if ($info === false) return false;

    switch ($info['mime']) {
        case 'image/jpeg': $img = @imagecreatefromjpeg($tmpPath); break;
        case 'image/png':  $img = @imagecreatefrompng($tmpPath);  break;
        case 'image/webp': $img = @imagecreatefromwebp($tmpPath); break;
        case 'image/gif':  $img = @imagecreatefromgif($tmpPath);  break;
        default: return false;
    }
    if (!$img) return false;

    $w = imagesx($img);
    $h = imagesy($img);

    $maxDim = 2400;
    $scale = min(1.0, $maxDim / max($w, $h));
    $outW = max(1, (int) round($w * $scale));
    $outH = max(1, (int) round($h * $scale));

    $canvas = imagecreatetruecolor($outW, $outH);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    if ($scale < 1.0) {
        imagecopyresampled($canvas, $img, 0, 0, 0, 0, $outW, $outH, $w, $h);
    } else {
        imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);
    }
    imagedestroy($img);

    $targetBytes = 400 * 1024;
    $quality = 88;
    $data = null;
    while ($quality >= 40) {
        ob_start();
        imagejpeg($canvas, null, $quality);
        $data = ob_get_clean();
        if (strlen($data) <= $targetBytes) break;
        $quality -= 8;
    }
    imagedestroy($canvas);

    if ($data === null) return false;
    return file_put_contents($destPath, $data) !== false;
}
