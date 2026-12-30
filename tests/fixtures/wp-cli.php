<?php

/** The WP-CLI messages a command prints. */
class WP_CLI
{
    public static array $output = [];

    public static function error(string $message): void
    {
        self::$output[] = ['error', $message];
    }

    public static function success(string $message): void
    {
        self::$output[] = ['success', $message];
    }
}
