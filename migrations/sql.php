<?php
/** Run a SQL file that may contain DELIMITER lines (as phpMyAdmin exports do). */
function runSqlFile(PDO $conn, $file) {
    $delimiter = ';';
    $buffer = '';
    foreach (file($file) as $line) {
        if (preg_match('/^DELIMITER\s+(\S+)/', $line, $match)) {
            $delimiter = $match[1];
            continue;
        }
        if ($buffer === '' && (trim($line) === '' || strpos($line, '--') === 0)) {
            continue;
        }
        $buffer .= $line;
        if (substr(rtrim($line), -strlen($delimiter)) === $delimiter) {
            $conn->exec(substr(rtrim($buffer), 0, -strlen($delimiter)));
            $buffer = '';
        }
    }
}
