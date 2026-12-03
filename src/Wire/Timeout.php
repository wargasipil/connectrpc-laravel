<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * Reads and writes the timeout headers: Connect-Timeout-Ms (Connect) and
 * grpc-timeout (gRPC-Web).
 */
final class Timeout
{
    /**
     * Parses Connect-Timeout-Ms: 1 to 10 ASCII digits of milliseconds.
     *
     * @return int|null milliseconds, or null when the header is absent
     *
     * @throws ConnectException invalid_argument for a bad value
     */
    public static function parseConnect(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (strlen($value) > 10) {
            throw new ConnectException(Code::InvalidArgument, sprintf('parse timeout: "%s" has >10 digits', $value));
        }
        if (! ctype_digit($value)) {
            throw new ConnectException(Code::InvalidArgument, sprintf('parse timeout: invalid value "%s"', $value));
        }

        return (int) $value;
    }

    /**
     * Parses grpc-timeout: 1 to 8 ASCII digits and a unit (H, M, S, m, u, n).
     *
     * @return int|null milliseconds (rounded up), or null when the header is
     *                  absent or the timeout is too long to matter
     *
     * @throws ConnectException invalid_argument for a bad value
     */
    public static function parseGrpc(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! preg_match('/^(\d{1,8})([HMSmun])$/', $value, $match)) {
            throw new ConnectException(Code::InvalidArgument, sprintf('protocol error: invalid grpc timeout value "%s"', $value));
        }
        $amount = (int) $match[1];
        $ms = match ($match[2]) {
            'H' => $amount * 3_600_000.0,
            'M' => $amount * 60_000.0,
            'S' => $amount * 1_000.0,
            'm' => (float) $amount,
            'u' => $amount / 1_000,
            default => $amount / 1_000_000,
        };
        if ($ms > PHP_INT_MAX / 2) {
            return null;
        }

        return (int) ceil($ms);
    }

    /**
     * Formats milliseconds for Connect-Timeout-Ms.
     */
    public static function encodeConnect(int $ms): string
    {
        return (string) max(0, min($ms, 9_999_999_999));
    }

    /**
     * Formats milliseconds for grpc-timeout, in the finest unit that fits 8 digits.
     */
    public static function encodeGrpc(int $ms): string
    {
        $ms = max(0, $ms);
        if ($ms < 100_000_000) {
            return $ms.'m';
        }
        $seconds = intdiv($ms, 1000);
        if ($seconds < 100_000_000) {
            return $seconds.'S';
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 100_000_000) {
            return $minutes.'M';
        }

        return min(intdiv($minutes, 60), 99_999_999).'H';
    }
}
