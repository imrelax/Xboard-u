<?php

// Run during the official image build and in CI, not on every request.
require __DIR__ . '/../vendor/autoload.php';

use Wikimedia\CSS\Parser\Parser;

foreach (['gd', 'fileinfo', 'zip', 'mbstring', 'iconv'] as $extension) {
    if (!extension_loaded($extension)) {
        throw new RuntimeException("Missing extension: $extension");
    }
}
if (!method_exists(ZipArchive::class, 'getStreamIndex')) {
    throw new RuntimeException('ZIP indexed streams are required');
}
foreach (['JPEG Support', 'PNG Support', 'WebP Support'] as $feature) {
    if (empty(gd_info()[$feature])) {
        throw new RuntimeException("Missing GD capability: $feature");
    }
}
$parser = Parser::newFromString('[data-xb="card"]{color:#003366}');
if (count($parser->parseStylesheet()->getRuleList()) !== 1 || $parser->getParseErrors()) {
    throw new RuntimeException('CSS parser failed');
}
$image = imagecreatetruecolor(8, 4);
imagealphablending($image, false);
imagesavealpha($image, true);
imagefilledrectangle($image, 0, 0, 3, 3, imagecolorallocatealpha($image, 0, 100, 200, 127));
foreach (['jpeg', 'png', 'webp'] as $format) {
    ob_start();
    $ok = ('image' . $format)($image);
    $bytes = ob_get_clean();
    $decoded = $bytes ? imagecreatefromstring($bytes) : false;
    if (!$ok || !$decoded || imagesx($decoded) !== 8 || imagesy($decoded) !== 4
        || getimagesizefromstring($bytes)['mime'] !== "image/$format") {
        throw new RuntimeException("GD $format round trip failed");
    }
    if ($format !== 'jpeg' && ((imagecolorat($decoded, 0, 0) >> 24) !== 127
        || (imagecolorat($decoded, 7, 0) >> 24) !== 0)) {
        throw new RuntimeException("GD $format lost transparency");
    }
    unset($decoded);
}
echo "Appearance runtime OK: ZIP, CSS, JPEG, PNG, WebP and alpha\n";
