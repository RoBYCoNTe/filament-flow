<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;
use SplFileInfo;

/**
 * The dates the package writes out follow the display timezone of Filament, as a test.
 *
 * A date formatted by hand — `$row->created_at->format('d/m/Y H:i')` — is told in the timezone
 * of the application, whatever the host chose for its people. A line that formats a date names
 * the timezone on the same line (`->timezone(FilamentTimezone::get())`, `->utc()`).
 *
 * The check is a search in the text: it catches the common shapes, not every way a date can be
 * printed. What is right as it is — a technical format, a day with no time — is listed in
 * EXCEPTIONS with its reason; an exception that matches no line any more fails the test too, so
 * the list stays short.
 */
class DatesFollowTheDisplayTimezoneTest extends TestCase
{
    /** A date formatted by hand: these methods with something between the brackets. */
    private const FORMATTED_BY_HAND = '/->(format|translatedFormat|isoFormat|toDateTimeString|toDayDateTimeString|toFormattedDateString|toDateString)\((?!\))|->(toDateTimeString|toDayDateTimeString|toFormattedDateString|toDateString)\(\)/';

    /** The line itself says in which timezone the date is told. */
    private const TIMEZONE_ON_THE_LINE = ['->timezone(', '->setTimezone(', '->utc()'];

    /**
     * What is right as it is: path => [a piece of the line => why].
     *
     * @var array<string,array<string,string>>
     */
    private const EXCEPTIONS = [
        'src/Definition/Notification.php' => [
            "->format((string) (\$template['format']" => 'The format of a notification template, not a date.',
        ],
        'src/Concerns/LogsTransitionHistory.php' => [
            '$at?->format(\DateTimeInterface::ATOM)' => 'ISO 8601 with its timezone, read back by the code.',
        ],
        'src/Services/ScheduledCheckRunner.php' => [
            "\$value->format('Y-m-d')" => 'A day with no time, read again at the midnight of the display timezone.',
        ],
    ];

    public function test_no_date_is_formatted_by_hand_in_the_timezone_of_the_application(): void
    {
        $offenders = [];

        foreach ($this->lines() as [$path, $number, $line]) {
            if ($this->excepted($path, $line) === null) {
                $offenders[] = "{$path}:{$number}  ".trim($line);
            }
        }

        $this->assertSame([], $offenders, implode("\n", [
            'A date is formatted by hand without naming its timezone.',
            'Put ->copy()->timezone(FilamentTimezone::get()) before the format, or — when the line',
            'is right as it is — add it to EXCEPTIONS in this test with the reason.',
            '',
            ...$offenders,
        ]));
    }

    public function test_every_exception_is_still_needed(): void
    {
        $used = [];

        foreach ($this->lines() as [$path, , $line]) {
            $piece = $this->excepted($path, $line);

            if ($piece !== null) {
                $used[$path.' → '.$piece] = true;
            }
        }

        $stale = [];

        foreach (self::EXCEPTIONS as $path => $pieces) {
            foreach (array_keys($pieces) as $piece) {
                if (! isset($used[$path.' → '.$piece])) {
                    $stale[] = $path.' → '.$piece;
                }
            }
        }

        $this->assertSame([], $stale, "These exceptions match no line any more: remove them.\n".implode("\n", $stale));
    }

    /** The piece of the exceptions that covers the line, or null when nothing does. */
    private function excepted(string $path, string $line): ?string
    {
        foreach (array_keys(self::EXCEPTIONS[$path] ?? []) as $piece) {
            if (str_contains($line, $piece)) {
                return $piece;
            }
        }

        return null;
    }

    /**
     * The lines that format a date by hand and do not name their timezone.
     *
     * @return list<array{0:string,1:int,2:string}>
     */
    private function lines(): array
    {
        $package = dirname(__DIR__, 3);
        $found = [];

        foreach (['src', 'resources/views'] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package.'/'.$root, RecursiveDirectoryIterator::SKIP_DOTS));

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $path = str_replace($package.'/', '', $file->getPathname());

                foreach (file($file->getPathname()) ?: [] as $index => $line) {
                    if (preg_match(self::FORMATTED_BY_HAND, $line) !== 1) {
                        continue;
                    }

                    foreach (self::TIMEZONE_ON_THE_LINE as $timezone) {
                        if (str_contains($line, $timezone)) {
                            continue 2;
                        }
                    }

                    $found[] = [$path, $index + 1, $line];
                }
            }
        }

        return $found;
    }
}
