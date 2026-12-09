<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Keeps people's contact details out of logs and exception reports
 * (ADR 0029 §5): phone numbers, email addresses and postal addresses.
 *
 *  - context and extra keys named like a personal field are replaced;
 *  - email addresses and Indian phone numbers in any text are replaced;
 *  - a database error shows its SQL with placeholders, never the values
 *    bound to it, and PostgreSQL's DETAIL line (which repeats the values
 *    of a conflicting row) loses its values;
 *  - an exception becomes its class, code, redacted message, file and line
 *    and trace, with any previous exception the same way.
 */
final class PersonalDataProcessor implements ProcessorInterface
{
    public const REDACTED = '[redacted]';

    /** Keys whose values are personal, whatever they hold. */
    private const KEYS = ['phone', 'mobile', 'email', 'address', 'city', 'pin_code', 'pincode'];

    private const EMAIL = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';

    /**
     * +91 98123 45621, 091-11-2345-6789, 011 23456789, 98123-45621: any
     * number with +91, 0091 or 0 before it, or a mobile number (6–9 first)
     * on its own; not a timestamp or an ID inside a longer token.
     */
    private const PHONE = '/(?<![0-9A-Za-z\-])(?:(?:(?:\+|00)91|0)[\s\-]?[1-9](?:[\s\-]?[0-9]){9}|[6-9][0-9]{4}[\s\-]?[0-9]{5})(?![0-9A-Za-z])/';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::text($record->message),
            context: self::values($record->context),
            extra: self::values($record->extra),
        );
    }

    public static function text(string $text): string
    {
        // Bound values written into the SQL of a QueryException's message.
        $text = (string) preg_replace_callback(
            '/\(Connection: [^,]*, (?:Host: [^,]*, Port: [^,]*, Database: [^,]*, )?SQL: (.*)\)$/s',
            fn (array $match): string => str_replace($match[1], (string) preg_replace("/'(?:[^']|'')*'/", '?', $match[1]), $match[0]),
            $text,
        );
        // DETAIL:  Key (tenant_id, gstin)=(…, 27…) already exists.
        $text = (string) preg_replace('/(DETAIL:\s+.*?\))=\((?:[^()]|\([^()]*\))*\)/', '$1=('.self::REDACTED.')', $text);
        $text = (string) preg_replace('/(DETAIL:\s+Failing row contains) \((?:[^()]|\([^()]*\))*\)/', '$1 ('.self::REDACTED.')', $text);
        $text = (string) preg_replace(self::EMAIL, self::REDACTED, $text);

        return (string) preg_replace(self::PHONE, self::REDACTED, $text);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function values(array $values, int $depth = 0): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && self::isPersonalKey($key)) {
                $values[$key] = $value === null ? null : self::REDACTED;
            } elseif (is_string($value)) {
                $values[$key] = self::text($value);
            } elseif (is_array($value)) {
                $values[$key] = $depth < 8 ? self::values($value, $depth + 1) : self::REDACTED;
            } elseif ($value instanceof Throwable) {
                $values[$key] = self::exception($value);
            }
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    public static function exception(Throwable $e, int $depth = 0): array
    {
        $message = $e instanceof QueryException
            ? 'SQLSTATE['.$e->getCode().'] '.self::sqlState($e).' (SQL: '.$e->getSql().')'
            : $e->getMessage();

        $report = [
            'class' => $e::class,
            'message' => self::text($message),
            'code' => $e->getCode(),
            'file' => $e->getFile().':'.$e->getLine(),
            'trace' => array_map(
                fn (array $frame): string => ($frame['file'] ?? '[internal]').':'.($frame['line'] ?? 0),
                $e->getTrace(),
            ),
        ];

        $previous = $e->getPrevious();
        if ($previous !== null && $depth < 3 && ! $e instanceof QueryException) {
            $report['previous'] = self::exception($previous, $depth + 1);
        }

        return $report;
    }

    private static function isPersonalKey(string $key): bool
    {
        $key = strtolower($key);

        foreach (self::KEYS as $personal) {
            if ($key === $personal || str_ends_with($key, '_'.$personal)) {
                return true;
            }
        }

        return false;
    }

    /** The driver's first line, without the DETAIL that repeats values. */
    private static function sqlState(QueryException $e): string
    {
        $driver = $e->getPrevious()?->getMessage() ?? '';

        return trim(explode("\n", $driver)[0]);
    }
}
