<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
foreach ([
    'vendor/bootstrap/css/bootstrap.min.css',
    'vendor/bootstrap/js/bootstrap.bundle.min.js',
    'vendor/bootstrap-icons/font/bootstrap-icons.css',
    'vendor/bootstrap-icons/font/fonts/bootstrap-icons.woff',
    'vendor/bootstrap-icons/font/fonts/bootstrap-icons.woff2',
] as $file) {
    if (! is_file($root.'/public/assets/'.$file) || filesize($root.'/public/assets/'.$file) === 0) {
        throw new RuntimeException('Aset lokal tidak ditemukan: public/assets/'.$file);
    }
}

$css = file_get_contents($root.'/resources/css/app.css');
$js = file_get_contents($root.'/resources/js/app.js');
if ($css === false || $js === false) {
    throw new RuntimeException('Source CSS/JavaScript tidak dapat dibaca.');
}
$css = str_replace("\r\n", "\n", $css);
$js = str_replace("\r\n", "\n", $js);
$cssImports = "@import 'bootstrap/dist/css/bootstrap.min.css';\n@import 'bootstrap-icons/font/bootstrap-icons.css';\n";
$jsImport = "import * as bootstrap from 'bootstrap';\n";
if (! str_starts_with($css, $cssImports) || ! str_starts_with($js, $jsImport)) {
    throw new RuntimeException('Import aset berubah; sesuaikan scripts/publish-assets.php.');
}
$css = substr($css, strlen($cssImports));
$js = substr($js, strlen($jsImport));
if (preg_match('/^\s*@import\b/m', $css) || preg_match('/^\s*(?:import|export)\b/m', $js)) {
    throw new RuntimeException('Aset lokal harus memakai CSS/JavaScript yang dapat dibaca langsung oleh browser.');
}
$js = "(() => {\n    const bootstrap = window.bootstrap;\n\n".$js."\n})();\n";

foreach (['app.css' => $css, 'app.js' => $js] as $name => $contents) {
    $path = $root.'/public/assets/'.$name;
    if ((! is_file($path) || file_get_contents($path) !== $contents) && file_put_contents($path, $contents, LOCK_EX) === false) {
        throw new RuntimeException('Aset tidak dapat ditulis: '.$path);
    }
}

echo 'CSS/JavaScript lokal siap; npm dan Vite tidak diperlukan.'.PHP_EOL;
