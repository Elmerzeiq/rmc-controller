<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Local MySQL schema/data backup; stores private SQL without printing row values.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = DB::connection();
if ($connection->getDriverName() !== 'mysql') {
    throw new RuntimeException('This backup script requires MySQL.');
}
$directory = storage_path('app/private/backups');
if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
    throw new RuntimeException('Cannot create the private backup directory.');
}
$path = $directory.'/before-table-cleanup-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.sql.gz';
$output = gzopen($path, 'wb9');
if ($output === false) {
    throw new RuntimeException('Cannot open the backup file.');
}
$write = static function (string $sql) use ($output): void {
    if (gzwrite($output, $sql) !== strlen($sql)) {
        throw new RuntimeException('Incomplete backup write.');
    }
};
$quoteIdentifier = static fn (string $name): string => '`'.str_replace('`', '``', $name).'`';
$pdo = $connection->getPdo();
$counts = [];
try {
    $connection->beginTransaction();
    $write("-- RMC Control backup before removing unused tables\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
    foreach ($connection->select('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'') as $record) {
        $table = array_values((array) $record)[0];
        $identifier = $quoteIdentifier($table);
        $definition = array_values((array) $connection->selectOne('SHOW CREATE TABLE '.$identifier))[1];
        $write("\nDROP TABLE IF EXISTS $identifier;\n$definition;\n");
        $count = 0;
        foreach ($connection->table($table)->cursor() as $row) {
            $fields = array_map($quoteIdentifier, array_keys((array) $row));
            $values = array_map(
                static fn ($value): string => $value === null ? 'NULL' : $pdo->quote((string) $value),
                array_values((array) $row),
            );
            $write(
                'INSERT INTO '.
                    $identifier.
                    ' ('.
                    implode(',', $fields).
                    ') VALUES ('.
                    implode(',', $values).
                    ");\n",
            );
            $count++;
        }
        $counts[$table] = $count;
    }
    $write("\nSET FOREIGN_KEY_CHECKS=1;\n");
    $connection->commit();
    if (! gzclose($output)) {
        throw new RuntimeException('Cannot finish the compressed backup.');
    }
} catch (Throwable $error) {
    if ($connection->transactionLevel() > 0) {
        $connection->rollBack();
    }
    if (is_resource($output)) {
        gzclose($output);
    }
    if (is_file($path)) {
        unlink($path);
    }
    throw $error;
}
echo json_encode(
    ['backup' => $path, 'database' => $connection->getDatabaseName(), 'rows' => $counts],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
).PHP_EOL;
