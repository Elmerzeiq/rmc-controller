<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__);
$output = dirname($root).'/RMC-Control-Laravel12.zip';
if (! is_file($root.'/public/build/manifest.json')) {
    throw new RuntimeException('Jalankan npm run build sebelum packaging.');
}
$zip = new ZipArchive;
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('ZIP tidak dapat dibuat.');
}
$excluded = ['.git', 'node_modules', 'tests', '.idea', '.vscode', '.openai'];
$filter = new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    function ($entry) use ($excluded, $root) {
        $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
        if ($entry->isDir() && in_array($entry->getFilename(), $excluded, true)) {
            return false;
        }
        if (str_starts_with($relative, 'storage/') && $entry->isDir()) {
            return false;
        }
        if (str_starts_with($relative, 'bootstrap/cache/') && $entry->getFilename() !== '.gitignore') {
            return false;
        }
        if ($entry->getFilename() === '.env.example') {
            return true;
        }
        if (
            str_starts_with($entry->getFilename(), '.env') ||
            $entry->getFilename() === 'auth.json' ||
            $relative === 'public/hot'
        ) {
            return false;
        }
        if (preg_match('/\\.(sqlite|log|zip)$/i', $entry->getFilename())) {
            return false;
        }

        return true;
    },
);
foreach (new RecursiveIteratorIterator($filter) as $file) {
    if (! $file->isFile()) {
        continue;
    }
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    $zip->addFile($file->getPathname(), 'rmc-controller/'.$relative);
}
foreach (
    [
        'storage/app/private',
        'storage/app/public',
        'storage/framework/cache/data',
        'storage/framework/sessions',
        'storage/framework/views',
        'storage/logs',
        'bootstrap/cache',
    ] as $dir
) {
    $zip->addEmptyDir('rmc-controller/'.$dir);
    $zip->addFromString('rmc-controller/'.$dir.'/.gitignore', "*\n!.gitignore\n");
}
$zip->close();
echo basename($output).
    ' ('.
    number_format(filesize($output) / 1048576, 2).
    ' MB) dibuat; rahasia dan runtime tidak disertakan.'.
    PHP_EOL;
