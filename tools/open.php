<?php

// php open.php <backup.bxb> <new file.tar.gz>
// Opens a backup without Paymenter and without the extension. It asks for the key you wrote down.
// Then: tar -xzf <new file.tar.gz>, and for the database: cat database/*.sql | mariadb <database>

[$self, $from, $to] = $argv + [null, null, null];
if (! $from || ! $to || ! extension_loaded('sodium')) {
    exit("php open.php <backup.bxb> <new file.tar.gz>, with PHP 8 and its extension sodium\n");
}
$written = getenv('BACKUP_KEY') ?: (fwrite(STDERR, 'The key you wrote down: ') ? fgets(STDIN) : '');
$hex = strtolower(preg_replace('/[^0-9a-f]/i', '', (string) $written));
$key = strlen($hex) === 72 ? hex2bin(substr($hex, 0, 64)) : '';
if ($key === '' || substr(hash('sha256', "bxbackup-sum$key"), 0, 8) !== substr($hex, 64)) {
    exit("This is not a whole key. It has nine groups of eight signs.\n");
}
$in = @fopen($from, 'rb') ?: exit("The backup cannot be read.\n");
if (fread($in, 8) !== "BXBACK1\n") {
    exit("This file is not a backup of a shop.\n");
}
if (fread($in, 8) !== substr(hash('sha256', "bxbackup-name$key"), 0, 8)) {
    exit("This backup was made with another key.\n");
}
umask(0077);
$out = @fopen($to, 'xb') ?: exit("$to is there already or cannot be written.\n");
$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
$last = false;
while (($piece = stream_get_contents($in, 65536 + 17)) !== '' && $piece !== false) {
    $open = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $piece);
    if ($open === false) {
        exit("The backup is damaged. What was opened until here is in $to.\n");
    }
    fwrite($out, $open[0]);
    $last = $open[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
}
fclose($out);
echo $last ? "Open: $to\n" : "The end of the backup is missing. What there was is in $to.\n";
