<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
chdir(__DIR__);
$files = [];
foreach (['public/index.php', 'snapshot.json'] as $path) {
    $files[$path] = hash_file('sha256', $path);
}
echo json_encode(['version'=>2, 'files'=>$files, 'bootstrap'=>[
    'path'=>'loader.php', 'sha256'=>hash_file('sha256', 'loader.php')
]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
