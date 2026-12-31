<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

/** Bytes in, whole lines out. */
class Lines
{
    /** @return callable(string, bool): void */
    public static function of(callable $line): callable
    {
        $wait = '';

        return function (string $bytes, bool $end) use (&$wait, $line): void {
            $wait .= $bytes;
            $from = 0;
            while (($at = strpos($wait, "\n", $from)) !== false) {
                $line(substr($wait, $from, $at - $from));
                $from = $at + 1;
            }
            $wait = $from ? substr($wait, $from) : $wait;
            if ($end && $wait !== '') {
                $line($wait);
                $wait = '';
            }
        };
    }
}
