<?php
$path = $argv[1] ?? '';
$seconds = (int) ($argv[2] ?? 20);
$l = @fopen($path, 'c');
if ($l === false || ! flock($l, LOCK_EX)) {
    fwrite(STDERR, "LOCK_FAIL\n");
    exit(2);
}
echo "LOCK_HELD\n";
flush();
sleep($seconds);
flock($l, LOCK_UN);
fclose($l);
