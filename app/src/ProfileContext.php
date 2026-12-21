<?php
declare(strict_types=1);

// Only the profile bridge bootstrap sets this context after verifying a one-time
// ticket and reloading the central account. It never creates an EIS-DOCS login.
final class ProfileContext
{
    private static ?array $bridge = null;
    public static function useBridge(array $account): void
    {
        if ((int)($account['user_id']??0)<1) throw new RuntimeException('Invalid profile identity');
        self::$bridge=$account;
    }
    public static function userId(): string {return self::$bridge!==null?(string)self::$bridge['user_id']:DocumentAccess::userId();}
    public static function impersonating(): bool {return self::$bridge!==null?false:Auth::impersonating();}
    public static function user(): ?array {return self::$bridge??Auth::user();}
}
