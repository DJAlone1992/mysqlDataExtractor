<?php

/**
 * Данный скрипт поможет перенести недостающие данные из одной БД в другую
 *
 * По умолчанию принимается, что структуры на обоих серверах одинаковые, но случилось так, что на сервере-реципиенте
 * частично утрачены данные с сервера-источника. Например, при ошибке репликации.
 *
 * Скрипт запускается на сервере-рецепиенте. Он создает файл с командами для mysqldump,
 * в котором будут команды для дампа только тех данных, которые отсутствуют на сервере-рецепиенте.
 * На выходе получается файл dump.sh (по умолчанию), который можно запустить на сервере-источнике,
 * и будет создан список файлов *.sql с необходимыми данными. Данные будут упакованы в архив dump.tar.gz.
 *
 * Архив требуется перенести с сервера-источника на сервер-реципиент, распаковать и импортировать в БД
 *
 */


/** =============== Конфигурация ================= */

/**
 * Настройки подключения к БД на сервере, куда будут переносится данные
 */
const MYSQL_USER = "root";
const MYSQL_PASS = "";
const MYSQL_HOST = "localhost";
const MYSQL_PORT = 3306;

/**
 * Настройки подключения к БД на сервере, с которого будут браться данные
 */
const MYSQL_USER_FROM = "root";
const MYSQL_PASS_FROM = "";
const MYSQL_HOST_FROM = "localhost";
const MYSQL_PORT_FROM = 3306;

/**
 * Фильтр по базе данных
 */
const DATABASE_NAME_FILTER = '';
const TABLE_NAME_FILTER = '';
/**
 * Имя выходного файла
 */
const FILENAME = 'dump';
/**
 * Пропускать пустые таблицы
 */
const SKIP_EMPTY = true;


const SYSTEM_TABLES_TO_IGNORE = [
    'information_schema',
    'mysql',
    'performance_schema',
    'sys'
];

$connection = new mysqli(MYSQL_HOST, MYSQL_USER, MYSQL_PASS, null, MYSQL_PORT);

if ($connection->connect_error) {
    die("Connection failed: " . $connection->connect_error);
}

$databasesToProcess = [];

$databasesResource = $connection->query("SHOW DATABASES");
while ($databaseName = $databasesResource->fetch_assoc()) {
    if (in_array($databaseName['Database'], SYSTEM_TABLES_TO_IGNORE)) {
        continue;
    }
    if (strlen(DATABASE_NAME_FILTER) > 0) {
        if (str_contains($databaseName['Database'], DATABASE_NAME_FILTER)) {
            $databasesToProcess[] = $databaseName['Database'];
        }
    } else {
        $databasesToProcess[] = $databaseName['Database'];
    }
}

$searchIndexQuery = $connection->prepare(
    "SELECT COLUMN_NAME,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_KEY='PRI'"
);

$searchTablesQuery = $connection->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?");

$totalProcessingQuery = [];

file_put_contents(FILENAME . '.sh', '#!/bin/bash' . PHP_EOL . PHP_EOL);

foreach ($databasesToProcess as $databaseName) {
    echo "Processing database: {$databaseName}\n";
    $searchTablesQuery->execute([$databaseName]);
    $searchTablesQuery->store_result();
    $searchTablesQuery->bind_result($table);
    while ($searchTablesQuery->fetch()) {
        if (strlen(TABLE_NAME_FILTER) > 0) {
            if (!str_contains($table, TABLE_NAME_FILTER)) {
                continue;
            }
        }
        $searchIndexQuery->bind_param('ss', $databaseName, $table);
        echo "\tProcessing table: {$table}\n";
        $searchIndexQuery->execute();
        $searchIndexQuery->store_result();
        $searchIndexQuery->bind_result($columnName, $dataType);
        while ($searchIndexQuery->fetch()) {
            echo "\t\t{$columnName} ({$dataType})\n";
            $query = "SELECT `{$columnName}` FROM `{$databaseName}`.`{$table}` ORDER BY `{$columnName}` ASC";
            $result = $connection->query($query);
            $indexes = [];
            while ($index = $result->fetch_column(0)) {
                $indexes[] = getDataTypeProcessFunction($dataType, $connection)($index);
            }
            $shFileLine = mysqlDumpLine($databaseName, $table, $columnName, $indexes);
            if (strlen($shFileLine) > 0) {
                file_put_contents(FILENAME . '.sh', $shFileLine, FILE_APPEND);
                $totalProcessingQuery[] = "{$databaseName}_{$table}.sql";
            }
        }
    }
}
file_put_contents(FILENAME . '.sh', 'touch list.txt' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'touch _run.sh' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'echo "#!/bin/bash" >> _run.sh' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'echo "_run.sh" >> list.txt' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'echo "touch list.txt" >> _run.sh' . PHP_EOL, FILE_APPEND);
foreach ($totalProcessingQuery as $file) {
    file_put_contents(FILENAME . '.sh', "echo '{$file}' >> list.txt" . PHP_EOL, FILE_APPEND);
    file_put_contents(FILENAME . '.sh', "echo 'mysql -h " . MYSQL_HOST . " -P " . MYSQL_PORT . " -u" . MYSQL_USER . " -p" . MYSQL_PASS . " < {$file}' >> _run.sh" . PHP_EOL, FILE_APPEND);
    file_put_contents(FILENAME . '.sh', "echo \"echo '{$file}' >> list.txt\" >> _run.sh" . PHP_EOL, FILE_APPEND);
}

file_put_contents(FILENAME . '.sh', 'echo "xargs rm < list.txt" >> _run.sh' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'echo "rm list.txt" >> _run.sh' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'echo "rm _run.sh" >> _run.sh' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'chmod a+x _run.sh' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'tar -czf ' . FILENAME . '.tar.gz -T list.txt' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'xargs rm < list.txt' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'rm list.txt' . PHP_EOL, FILE_APPEND);
file_put_contents(FILENAME . '.sh', 'rm ' . FILENAME . '.sh' . PHP_EOL, FILE_APPEND);
shell_exec('chmod +x ' . FILENAME . '.sh');


function mysqlDumpLine(string $database, string $table, string $column, array $values): string
{
    $filter = '';
    if (SKIP_EMPTY && count($values) == 0) {
        return '';
    } elseif (count($values) > 0) {
        $filter = '--where="' . $column . ' NOT IN (' . implode(',', $values) . ')"';
    }
    return "mysqldump -h " . MYSQL_HOST_FROM . " -P " . MYSQL_PORT_FROM . " -u" . MYSQL_USER_FROM . " -p" . MYSQL_PASS_FROM . " -c -K -e --hex-blob -l -n --order-by-primary -Q --tz-utc --no-create-info --no-autocommit -B {$database} --tables {$table} {$filter} > {$database}_{$table}.sql" . PHP_EOL . PHP_EOL;
}

function getDataTypeProcessFunction(string $dataType, mysqli $connection): callable
{
    switch (strtoupper($dataType)) {
        case 'CHAR':
        case 'VARCHAR':
        case 'TEXT':
        case 'TINYTEXT':
        case 'MEDIUMTEXT':
        case 'LONGTEXT':
        case 'DATE':
        case 'TIME':
        case 'DATETIME':
        case 'TIMESTAMP':
            return function ($value) {
                global $connection;
                return "'{$connection->real_escape_string($value)}'";
            };
            break;
        default:
            return function ($value) {
                return $value;
            };
    }
}
