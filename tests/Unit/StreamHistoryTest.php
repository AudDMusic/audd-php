<?php

declare(strict_types=1);

namespace AudD\Tests\Unit;

use AudD\AudD;
use AudD\AudDEvent;
use AudD\Errors\AudDException;
use AudD\Errors\AudDInvalidRequestException;
use AudD\Errors\AudDRateLimitException;
use AudD\Errors\AudDSerializationException;
use AudD\Errors\AudDSubscriptionException;
use AudD\Errors\ErrorMapping;
use AudD\Models\StreamCallbackMatch;
use AudD\Models\StreamPlay;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Stored plays and airplay reports: `plays`, `playsPage`, `report` and `reportFile`.
 */
final class StreamHistoryTest extends TestCase
{
    private const DAY = 86400;
    private const START = 1797724800; // 2026-12-20 00:00 UTC
    private const END = self::START + self::DAY;

    private const PLAYS = [
        [
            'play_id' => 'pl_47960ecf3bd0259a',
            'start_time' => 1797762703,
            'radio_id' => 7,
            'timestamp' => '2026-12-20 10:31:43',
            'play_length' => 111,
            'results' => [
                [
                    'score' => 100,
                    'artist' => 'Alan Walker, A$AP Rocky',
                    'title' => 'Live Fast (PUBGM)',
                    'album' => 'Live Fast (PUBGM)',
                    'release_date' => '2019-07-25',
                    'label' => 'MER Recordings',
                    'timecode' => '00:42',
                    'song_link' => 'https://lis.tn/LiveFastPUBGM',
                ],
                ['score' => 80, 'artist' => 'Somebody Else', 'title' => 'Live Fast (Cover)', 'timecode' => '00:42'],
            ],
        ],
        [
            'play_id' => 'pl_1c05a7e2f4b8d913',
            'start_time' => 1797762962,
            'radio_id' => 8,
            'timestamp' => '2026-12-20 10:36:02',
            'play_length' => null,
            'results' => [
                [
                    'score' => 87,
                    'artist' => 'Alan Walker, A$AP Rocky',
                    'title' => 'Live Fast (PUBGM)',
                    'timecode' => '00:09',
                    'isrc' => 'NOG841903010',
                    'upc' => '886447859193',
                ],
            ],
        ],
        [
            'play_id' => 'pl_5e21bb07c96f3a48',
            'start_time' => 1797763215,
            'radio_id' => 7,
            'timestamp' => '2026-12-20 10:40:15',
            'play_length' => 187,
            'results' => [['score' => 100, 'timecode' => '00:31', 'audio_id' => 146]],
        ],
    ];

    private const ROWS = [
        [
            'radio_id' => 7,
            'date' => '2026-12-20',
            'artist' => 'Alan Walker, A$AP Rocky',
            'title' => 'Live Fast (PUBGM)',
            'album' => 'Live Fast (Album)',
            'label' => 'MER Recordings',
            'isrc' => 'NOG841903010',
            'upc' => '886447859193',
            'plays' => 14,
            'play_length' => 1554,
        ],
        [
            'radio_id' => 7,
            'date' => '2026-12-20',
            'artist' => '',
            'title' => '',
            'album' => '',
            'label' => '',
            'isrc' => '',
            'upc' => '',
            'audio_id' => 146,
            'plays' => 2,
            'play_length' => 374,
        ],
    ];

    private const CSV_HEADERS = [
        'Content-Type' => 'text/csv; charset=utf-8',
        'Content-Disposition' => 'attachment; filename="audd-airplay-20261220-20261220.csv"',
    ];

    private MockHttp $mock;

    // ---------------------------------------------------------------- one page of plays

    public function testPlaysPageReturnsTypedPlays(): void
    {
        $page = $this->audd(self::page(self::PLAYS, 'abc'))->streams()
            ->playsPage([7, 8], fromTime: self::START, toTime: self::END, order: 'desc', limit: 3);

        self::assertSame([
            ['radio_id' => '7,8', 'from_time' => '1797724800', 'to_time' => '1797811200', 'order' => 'desc', 'limit' => '3'],
        ], $this->asked('getStreamPlays'));
        self::assertSame('abc', $page->next_cursor);
        self::assertCount(3, $page->plays);
        [$first, $second, $third] = $page->plays;

        self::assertSame('pl_47960ecf3bd0259a', $first->play_id);
        self::assertSame(1797762703, $first->start_time);
        self::assertSame(7, $first->radio_id);
        self::assertSame('2026-12-20 10:31:43', $first->timestamp);
        self::assertSame(111, $first->play_length);
        self::assertSame('Alan Walker, A$AP Rocky', $first->song->artist);
        self::assertSame('https://lis.tn/LiveFastPUBGM', $first->song->song_link);
        self::assertSame(['Live Fast (Cover)'], array_map(static fn ($song) => $song->title, $first->alternatives));
        self::assertSame(self::PLAYS[0], $first->rawResponse);
        self::assertSame([], $first->extras);

        self::assertNull($second->play_length);
        self::assertSame('NOG841903010', $second->song->isrc);
        self::assertSame('886447859193', $second->song->upc);

        self::assertSame(146, $third->song->audio_id);
        self::assertSame('', $third->song->artist);
        self::assertNull($third->song->song_link);
    }

    public function testCodeForACallbackMatchWorksWithAPlay(): void
    {
        $describe = static fn (StreamCallbackMatch $match): string => "{$match->radio_id}: {$match->song->title}";

        self::assertSame('7: Live Fast (PUBGM)', $describe(new StreamPlay(self::PLAYS[0])));
    }

    public function testPlaysPageSendsOnlyWhatWasGiven(): void
    {
        $streams = $this->audd(...self::emptyPages(3))->streams();
        $page = $streams->playsPage();
        $streams->playsPage(cursor: 'abc');
        $streams->playsPage(0, fromTime: 0, toTime: 5);

        self::assertSame([
            [],
            ['cursor' => 'abc'],
            ['radio_id' => '0', 'from_time' => '0', 'to_time' => '5'],
        ], $this->asked('getStreamPlays'));
        self::assertSame([], $page->plays);
        self::assertNull($page->next_cursor);
    }

    public function testAnswersOfTheWrongKindHaveNoPlays(): void
    {
        $streams = $this->audd(
            self::success(['plays' => ['no play', 5, null, [1, 2], ['play_id' => 'pl_1'], new \stdClass()], 'next_cursor' => '']),
            self::success(['plays' => 'none', 'next_cursor' => ['a' => 1]]),
            self::success('none'),
            self::success(null),
        )->streams();

        $page = $streams->playsPage();
        self::assertSame(['pl_1', null], array_map(static fn (StreamPlay $play) => $play->play_id, $page->plays));
        self::assertNull($page->next_cursor);
        for ($i = 0; $i < 3; $i++) {
            $page = $streams->playsPage();
            self::assertSame([], $page->plays);
            self::assertNull($page->next_cursor);
        }
    }

    // ---------------------------------------------------------------- times and streams

    public function testTimesAsDatesAndAsSeconds(): void
    {
        $streams = $this->audd(...self::emptyPages(3))->streams();
        $streams->playsPage(
            '7,8',
            fromTime: new \DateTimeImmutable('2026-12-20 01:00', new \DateTimeZone('Europe/Berlin')),
            toTime: new \DateTime('2026-12-20 23:59:59.999999 UTC'),
        );
        $streams->playsPage(fromTime: new \DateTimeImmutable('1969-12-31 23:59:58.5 UTC'), toTime: self::END);
        iterator_to_array($streams->plays([7], new \DateTimeImmutable('2026-12-20 UTC'), new \DateTimeImmutable('2026-12-21 UTC')));

        self::assertSame([
            ['radio_id' => '7,8', 'from_time' => '1797724800', 'to_time' => '1797811199'],
            ['from_time' => '-2', 'to_time' => '1797811200'],
            ['radio_id' => '7', 'from_time' => '1797724800', 'to_time' => '1797811200', 'order' => 'asc', 'limit' => '100'],
        ], $this->asked('getStreamPlays'));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function methods(): iterable
    {
        yield 'plays' => ['plays', []];
        yield 'playsPage' => ['playsPage', []];
        yield 'report' => ['report', ['fromTime' => self::START, 'toTime' => self::END]];
        yield 'reportFile' => ['reportFile', ['fromTime' => self::START, 'toTime' => self::END, 'format' => 'csv']];
    }

    /**
     * It would mean all the streams. `plays` says so at once, not when the first play is read.
     *
     * @dataProvider methods
     *
     * @param array<string, mixed> $parameters
     */
    public function testAnEmptyRadioIdIsRefused(string $method, array $parameters): void
    {
        $streams = $this->audd()->streams();
        foreach ([[], ''] as $nothing) {
            try {
                $streams->{$method}(...$parameters, radioId: $nothing);
                self::fail('expected an AudDInvalidRequestException');
            } catch (AudDInvalidRequestException $e) {
                self::assertStringContainsString('radioId is empty', $e->getMessage());
            }
        }
        self::assertSame([], $this->mock->history);
    }

    /**
     * `plays` would ask for thousands of ranges.
     *
     * @dataProvider methods
     *
     * @param array<string, mixed> $parameters
     */
    public function testATimeInMillisecondsIsRefused(string $method, array $parameters): void
    {
        $streams = $this->audd()->streams();
        foreach (['fromTime' => self::START * 1000, 'toTime' => 100_000_000_001] as $name => $milliseconds) {
            try {
                $streams->{$method}(...[...$parameters, $name => $milliseconds]);
                self::fail('expected an AudDInvalidRequestException');
            } catch (AudDInvalidRequestException $e) {
                self::assertStringContainsString("\${$name} is in milliseconds", $e->getMessage());
            }
        }
        self::assertSame([], $this->mock->history);
    }

    public function testATimeInTheFarFutureIsATime(): void
    {
        $streams = $this->audd(...self::emptyPages(2))->streams();
        $streams->playsPage(toTime: 100_000_000_000);
        $streams->playsPage(toTime: new \DateTimeImmutable('9999-12-31 UTC'));

        self::assertSame(
            [['to_time' => '100000000000'], ['to_time' => '253402214400']],
            $this->asked('getStreamPlays'),
        );
    }

    // ---------------------------------------------------------------- extra parameters

    public function testExtraParametersGoWithEveryRequest(): void
    {
        $extra = ['new' => '1', 'radio_id' => '9', 'order' => 'up', 'limit' => '5', 'timezone' => 'Asia/Tokyo'];
        $streams = $this->audd(self::page(self::PLAYS, 'one'), self::page([], 'two'), ...self::emptyPages(2))->streams();
        iterator_to_array($streams->plays(7, extraParameters: $extra));
        $streams->playsPage(cursor: 'abc', extraParameters: $extra);

        self::assertEquals([
            // Typed parameters win.
            ['new' => '1', 'timezone' => 'Asia/Tokyo', 'radio_id' => '7', 'order' => 'asc', 'limit' => '100'],
            // The cursor stands for the streams, the times and the order: the API refuses other values.
            ['new' => '1', 'timezone' => 'Asia/Tokyo', 'limit' => '100', 'cursor' => 'one'],
            ['new' => '1', 'timezone' => 'Asia/Tokyo', 'limit' => '100', 'cursor' => 'two'],
            [...$extra, 'cursor' => 'abc'],
        ], $this->asked('getStreamPlays'));

        $range = ['from_time' => (string) self::START, 'to_time' => (string) self::END];
        $streams = $this->audd(self::success(['rows' => []]), new Response(200, self::CSV_HEADERS, 'x'))->streams();
        $streams->report(self::START, self::END, timezone: 'Europe/Berlin', extraParameters: $extra);
        $streams->reportFile(self::START, self::END, 'csv', timezone: 'Europe/Berlin', extraParameters: $extra);
        self::assertEquals([
            [...$extra, ...$range, 'timezone' => 'Europe/Berlin'],
            [...$extra, ...$range, 'timezone' => 'Europe/Berlin', 'format' => 'csv'],
        ], $this->asked('getStreamReport'));
    }

    public function testExtraParametersStandInForTypedOnesThatWereNotGiven(): void
    {
        $streams = $this->audd(self::page([], 'one'), ...self::emptyPages(1))->streams();
        iterator_to_array($streams->plays(extraParameters: ['radio_id' => '9']));

        self::assertEquals([
            ['radio_id' => '9', 'order' => 'asc', 'limit' => '100'],
            ['cursor' => 'one', 'limit' => '100'],
        ], $this->asked('getStreamPlays'));
    }

    public function testExtraParametersGoWithEachPartOfALongRange(): void
    {
        [$border, $end] = [(string) (self::START + 90 * self::DAY), (string) (self::START + 100 * self::DAY)];
        $extra = ['new' => '1', 'from_time' => '5', 'to_time' => '6'];
        $streams = $this->audd(self::page([], 'one'), ...self::emptyPages(2))->streams();
        iterator_to_array($streams->plays(fromTime: self::START, toTime: (int) $end, extraParameters: $extra));

        self::assertEquals([
            ['new' => '1', 'from_time' => (string) self::START, 'to_time' => $border, 'order' => 'asc', 'limit' => '100'],
            ['new' => '1', 'cursor' => 'one', 'limit' => '100'],
            ['new' => '1', 'from_time' => $border, 'to_time' => $end, 'order' => 'asc', 'limit' => '100'],
        ], $this->asked('getStreamPlays'));
    }

    // ---------------------------------------------------------------- all the plays

    public function testPlaysGoesThroughAllThePages(): void
    {
        $plays = $this->audd(
            self::page([self::PLAYS[0], self::PLAYS[1]], 'one'),
            self::page([], '0'),
            self::page([self::PLAYS[2]], null),
        )->streams()->plays(7, fromTime: self::START, toTime: self::END, pageSize: 2);

        self::assertCount(0, $this->mock->history, 'the first request is sent when the first play is read');
        self::assertSame('pl_47960ecf3bd0259a', $plays->current()->play_id);
        $plays->next();
        self::assertSame('pl_1c05a7e2f4b8d913', $plays->current()->play_id);
        self::assertCount(1, $this->mock->history, 'the next page is requested after the last play of this one');
        $plays->next();
        self::assertSame('pl_5e21bb07c96f3a48', $plays->current()->play_id);
        $plays->next();
        self::assertFalse($plays->valid());
        self::assertSame([
            ['radio_id' => '7', 'from_time' => '1797724800', 'to_time' => '1797811200', 'order' => 'asc', 'limit' => '2'],
            ['cursor' => 'one', 'limit' => '2'],
            ['cursor' => '0', 'limit' => '2'],
        ], $this->asked('getStreamPlays'));
    }

    /** An array has one element for each key, so a key that comes twice would lose a play. */
    public function testPlaysHaveKeysOfTheirOwnAcrossPagesAndParts(): void
    {
        $plays = $this->audd(
            self::page([self::PLAYS[0], self::PLAYS[1]], 'one'),
            self::page([self::PLAYS[2]], null),
            self::page([self::PLAYS[0]], null),
        )->streams()->plays(fromTime: self::START, toTime: self::START + 100 * self::DAY);

        self::assertSame([0, 1, 2, 3], array_keys(iterator_to_array($plays)));
    }

    public function testPlaysWithoutATimeLeavesItToTheApi(): void
    {
        $plays = $this->audd(self::page(self::PLAYS, null))->streams()->plays();

        self::assertCount(3, iterator_to_array($plays));
        self::assertSame([['order' => 'asc', 'limit' => '100']], $this->asked('getStreamPlays'));
    }

    public function testPlaysSplitsALongRange(): void
    {
        [$a, $b, $c, $d] = [self::START, self::START + 90 * self::DAY, self::START + 180 * self::DAY, self::START + 200 * self::DAY];
        foreach (['asc' => [[$a, $b], [$b, $c], [$c, $d]], 'desc' => [[$c, $d], [$b, $c], [$a, $b]]] as $order => $parts) {
            $plays = $this->audd(self::page([], 'more'), ...self::emptyPages(3))->streams()
                ->plays([7, 8], fromTime: $a, toTime: $d, order: $order, pageSize: 1000);
            self::assertCount(0, iterator_to_array($plays));

            $asked = $this->asked('getStreamPlays');
            self::assertSame(['cursor' => 'more', 'limit' => '1000'], $asked[1]);
            unset($asked[1]);
            self::assertSame(array_map(static fn (array $part) => [
                'radio_id' => '7,8', 'from_time' => (string) $part[0], 'to_time' => (string) $part[1], 'order' => $order, 'limit' => '1000',
            ], $parts), array_values($asked));
        }
    }

    /** Each part of the range is a request, so a date that means "no end" would be a thousand of them. */
    public function testPlaysRefusesARangeOfMoreThan100Years(): void
    {
        $years100 = 36_525 * self::DAY;
        $streams = $this->audd()->streams();
        foreach ([self::START + $years100 + 1, 9_999_999_999, new \DateTimeImmutable('9999-12-31')] as $toTime) {
            try {
                $streams->plays(fromTime: self::START, toTime: $toTime);
                self::fail('expected an AudDInvalidRequestException');
            } catch (AudDInvalidRequestException $e) {
                self::assertStringContainsString('more than 100 years apart. Leave $toTime out', $e->getMessage());
            }
        }
        $streams->plays(fromTime: self::START, toTime: self::START + $years100);
        $streams->plays(fromTime: 0); // everything until now
        self::assertSame([], $this->mock->history);
    }

    public function testPlaysAsksForUpTo91DaysAtOnce(): void
    {
        [$border, $end] = [self::START + 90 * self::DAY, self::START + 91 * self::DAY];
        $streams = $this->audd(...self::emptyPages(3))->streams();
        iterator_to_array($streams->plays(fromTime: self::START, toTime: $end));
        iterator_to_array($streams->plays(fromTime: self::START, toTime: $end + 1));

        self::assertSame([
            ['from_time' => (string) self::START, 'to_time' => (string) $end, 'order' => 'asc', 'limit' => '100'],
            ['from_time' => (string) self::START, 'to_time' => (string) $border, 'order' => 'asc', 'limit' => '100'],
            ['from_time' => (string) $border, 'to_time' => (string) ($end + 1), 'order' => 'asc', 'limit' => '100'],
        ], $this->asked('getStreamPlays'));
    }

    /**
     * The clock of this computer can be fast. A last part of some seconds would
     * then begin in the future for the API, and the API refuses that.
     */
    public function testPlaysUntilNowDoesNotEndWithATinyPart(): void
    {
        $since = time() - 90 * self::DAY - 5;
        $longAgo = $since - 90 * self::DAY;
        $streams = $this->audd(...self::emptyPages(5))->streams();
        iterator_to_array($streams->plays(fromTime: $since));
        iterator_to_array($streams->plays(fromTime: $longAgo));
        iterator_to_array($streams->plays(fromTime: $longAgo, order: 'desc'));

        // The newest part has no `to_time`: the API's own clock says when it's now.
        self::assertSame([
            ['from_time' => (string) $since, 'order' => 'asc', 'limit' => '100'],
            ['from_time' => (string) $longAgo, 'to_time' => (string) $since, 'order' => 'asc', 'limit' => '100'],
            ['from_time' => (string) $since, 'order' => 'asc', 'limit' => '100'],
            ['from_time' => (string) $since, 'order' => 'desc', 'limit' => '100'],
            ['from_time' => (string) $longAgo, 'to_time' => (string) $since, 'order' => 'desc', 'limit' => '100'],
        ], $this->asked('getStreamPlays'));
    }

    public function testEachPageIsRequestedWithTheCurrentToken(): void
    {
        $audd = $this->audd(self::page([self::PLAYS[0]], 'one'), self::page([], null));
        foreach ($audd->streams()->plays() as $play) {
            $audd->setApiToken('new');
        }

        self::assertCount(2, $this->mock->history);
        self::assertStringEndsWith('&api_token=t', (string) $this->mock->history[0]['request']->getBody());
        self::assertStringEndsWith('&api_token=new', (string) $this->mock->history[1]['request']->getBody());
    }

    /** Two pages at once can be more than PHP's memory limit allows. */
    public function testAPageIsLetGoBeforeTheNextOneIsRequested(): void
    {
        $first = null;
        $kept = null;
        $audd = $this->audd(
            self::page([self::PLAYS[0], self::PLAYS[1]], 'one'),
            static function () use (&$first, &$kept): Response {
                $kept = $first->get();
                return self::page([], null);
            },
        );
        foreach ($audd->streams()->plays() as $play) {
            $first ??= \WeakReference::create($play);
        }

        self::assertCount(2, $this->mock->history);
        self::assertNull($kept);
    }

    // ---------------------------------------------------------------- the report

    public function testReportReturnsTypedRows(): void
    {
        $streams = $this->audd(self::success(['rows' => self::ROWS]), ...array_fill(0, 2, self::success(['rows' => []])))->streams();
        [$first, $second] = $streams->report(self::START, self::END, 7, ['stream', 'song', 'day'], 'Europe/Berlin');

        self::assertSame(7, $first->radio_id);
        self::assertSame('2026-12-20', $first->date);
        self::assertSame('Alan Walker, A$AP Rocky', $first->artist);
        self::assertSame('Live Fast (PUBGM)', $first->title);
        self::assertSame('Live Fast (Album)', $first->album);
        self::assertSame('MER Recordings', $first->label);
        self::assertSame('NOG841903010', $first->isrc);
        self::assertSame('886447859193', $first->upc);
        self::assertNull($first->audio_id);
        self::assertSame(14, $first->plays);
        self::assertSame(1554, $first->play_length);
        self::assertSame(self::ROWS[0], $first->rawResponse);
        self::assertSame(146, $second->audio_id);
        self::assertSame([], $second->extras);

        $day = new \DateTimeImmutable('2026-12-20 UTC');
        self::assertSame([], $streams->report($day, $day->modify('+1 day')));
        $streams->report(self::START, self::END, groupBy: 'song,day');
        self::assertSame([
            [
                'from_time' => '1797724800', 'to_time' => '1797811200', 'radio_id' => '7',
                'group_by' => 'stream,song,day', 'timezone' => 'Europe/Berlin',
            ],
            ['from_time' => '1797724800', 'to_time' => '1797811200'],
            ['from_time' => '1797724800', 'to_time' => '1797811200', 'group_by' => 'song,day'],
        ], $this->asked('getStreamReport'));
    }

    public function testReportSkipsWhatIsNoRow(): void
    {
        $streams = $this->audd(
            self::success(['rows' => ['no row', 5, null, [1, 2], ['artist' => 'A'], new \stdClass()]]),
            self::success(['rows' => 'none']),
            self::success('none'),
            self::success(null),
        )->streams();

        $rows = $streams->report(self::START, self::END);
        self::assertSame(['A', ''], array_map(static fn ($row) => $row->artist, $rows));
        for ($i = 0; $i < 3; $i++) {
            self::assertSame([], $streams->report(self::START, self::END));
        }
    }

    // ---------------------------------------------------------------- the report as a file

    public function testReportFileReturnsTheFile(): void
    {
        $csv = "radio_id,artist\r\n7,\"Bj\u{f6}rk\"\r\n";
        $xlsx = "PK\x03\x04\xff\x00\xfe";
        $streams = $this->audd(
            new Response(200, self::CSV_HEADERS, $csv),
            new Response(200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], $xlsx),
        )->streams();

        $file = $streams->reportFile(self::START, self::END, 'csv');
        self::assertSame($csv, $file->content);
        self::assertSame('audd-airplay-20261220-20261220.csv', $file->filename);

        $file = $streams->reportFile(self::START, self::END, format: 'xlsx', radioId: [7, 8], groupBy: ['song'], timezone: 'UTC');
        self::assertSame($xlsx, $file->content);
        self::assertSame('audd-airplay.xlsx', $file->filename);

        self::assertSame([
            ['from_time' => '1797724800', 'to_time' => '1797811200', 'format' => 'csv'],
            [
                'from_time' => '1797724800', 'to_time' => '1797811200', 'radio_id' => '7,8',
                'group_by' => 'song', 'timezone' => 'UTC', 'format' => 'xlsx',
            ],
        ], $this->asked('getStreamReport'));
    }

    public function testAPrintedReportFileDoesNotShowTheReport(): void
    {
        $file = $this->audd(new Response(200, self::CSV_HEADERS, 'a very long report'))->streams()
            ->reportFile(self::START, self::END, 'csv');
        ob_start();
        var_dump($file);
        $printed = ob_get_clean() . print_r($file, true);

        self::assertStringNotContainsString('a very long report', $printed);
        self::assertSame(2, substr_count($printed, 'audd-airplay-20261220-20261220.csv'));
    }

    /** @return iterable<array{string, string}> */
    public static function fileNames(): iterable
    {
        yield ['attachment; filename=report.csv; size=5', 'report.csv'];
        yield ['attachment; filename="airplay report.csv"; size=5', 'airplay report.csv'];
        yield ['attachment; filename="../../etc/report.csv"', 'report.csv'];
        yield ['attachment; filename="C:\\temp\\report.csv"', 'report.csv'];
        yield ['attachment; filename="a\\b/c\\report.csv"', 'report.csv'];
        yield ['attachment; filename=".htaccess"', 'htaccess'];
        yield ['attachment; filename="reports/.."', 'audd-airplay.csv'];
        yield ['attachment; filename="reports/"', 'audd-airplay.csv'];
        yield ['attachment; filename=""', 'audd-airplay.csv'];
        yield ['attachment', 'audd-airplay.csv'];
    }

    /** @dataProvider fileNames */
    public function testTheFileNameHasNoFolder(string $header, string $name): void
    {
        $file = $this->audd(new Response(200, ['Content-Disposition' => $header] + self::CSV_HEADERS, 'x'))->streams()
            ->reportFile(self::START, self::END, 'csv');

        self::assertSame($name, $file->filename);
    }

    /** The type of the answer says whether it's a file, and not what is in it. */
    public function testAFileIsNeverReadAsJson(): void
    {
        $body = '{"status":"error","error":{"error_code":612,"error_message":"no"}}';
        $file = $this->audd(new Response(200, self::CSV_HEADERS, $body))->streams()
            ->reportFile(self::START, self::END, 'csv');

        self::assertSame($body, $file->content);
    }

    /** @return iterable<string, array{Response}> */
    public static function answersWithoutAFile(): iterable
    {
        yield 'JSON without an error' => [self::success(['rows' => self::ROWS])];
        yield 'a web page' => [new Response(200, ['Content-Type' => 'Text/HTML ; charset=utf-8'], '<html>Sign in to this network</html>')];
        yield 'no content type' => [new Response(200, [], 'radio_id,artist')];
    }

    /** @dataProvider answersWithoutAFile */
    public function testAnAnswerWithoutAFileIsASerializationException(Response $answer): void
    {
        $streams = $this->audd($answer)->streams();
        try {
            $streams->reportFile(self::START, self::END, 'csv');
            self::fail('expected an AudDSerializationException');
        } catch (AudDSerializationException $e) {
            self::assertSame((string) $answer->getBody(), $e->rawText);
        }
    }

    // ---------------------------------------------------------------- errors, repeating, time limits

    public function testErrorsOfTheApi(): void
    {
        $tooLong = MockHttp::jsonResponse(200, ['status' => 'error', 'error' => [
            'error_code' => 612,
            'error_message' => 'Getting stream plays failed: from `from_time` to `to_time` can be at most 93 days.',
        ]], ['Content-Type' => 'application/json; charset=utf-8']);
        $streams = $this->audd($tooLong, $tooLong, $tooLong, $tooLong)->streams();
        $calls = [
            static fn () => $streams->plays(fromTime: self::START)->current(),
            static fn () => $streams->playsPage(fromTime: 1, toTime: self::START),
            static fn () => $streams->report(1, self::START),
            static fn () => $streams->reportFile(1, self::START, 'xlsx'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('expected an AudDInvalidRequestException');
            } catch (AudDInvalidRequestException $e) {
                self::assertSame(612, $e->errorCode);
                self::assertStringContainsString('at most 93 days', $e->apiMessage);
            }
        }
        self::assertCount(4, $this->mock->history); // only plays() splits a long range

        self::assertSame(AudDRateLimitException::class, ErrorMapping::classForCode(613));
        $this->expectException(AudDSubscriptionException::class);
        $this->audd(MockHttp::jsonResponse(200, [
            'status' => 'error',
            'error' => ['error_code' => 904, 'error_message' => 'getStreamPlays is not available with your api_token.'],
        ]))->streams()->playsPage();
    }

    /** @return iterable<string, array{Response}> */
    public static function httpErrors(): iterable
    {
        yield 'an error of the API' => [MockHttp::jsonResponse(400, [
            'status' => 'error',
            'error' => ['error_code' => 906, 'error_message' => 'invalid radio_id.'],
        ])];
        yield 'other JSON' => [MockHttp::jsonResponse(503, ['err' => 'boom'])];
        yield 'a web page' => [new Response(502, ['Content-Type' => 'text/html'], '<html>bad gateway</html>')];
        yield 'with the type of a file' => [new Response(404, self::CSV_HEADERS, 'not found')];
    }

    /** @dataProvider httpErrors */
    public function testAnHttpErrorIsTheSameExceptionAsInOtherCalls(Response $answer): void
    {
        $streams = $this->audd(...array_fill(0, 12, $answer))->streams();
        $thrown = [];
        foreach (['list' => [], 'playsPage' => [], 'report' => [1, 2], 'reportFile' => [1, 2, 'csv']] as $method => $parameters) {
            try {
                $streams->{$method}(...$parameters);
                self::fail("expected an exception from {$method}()");
            } catch (AudDException $e) {
                $thrown[$method] = $e::class . ': ' . $e->getMessage();
            }
        }
        self::assertCount(1, array_unique($thrown), implode("\n", $thrown));
    }

    public function testRequestsAreRepeated(): void
    {
        $failed = MockHttp::failedAfterSending('the connection broke', ['request_size' => 200]);
        $streams = $this->audd(
            new Response(502),
            $failed,
            self::page(self::PLAYS, null),
            new Response(429),
            self::success(['rows' => self::ROWS]),
            $failed,
            new Response(503),
            new Response(200, self::CSV_HEADERS, 'x'),
        )->streams();

        self::assertCount(3, $streams->playsPage()->plays);
        self::assertCount(2, $streams->report(self::START, self::END));
        self::assertSame('x', $streams->reportFile(self::START, self::END, 'csv')->content);
        self::assertCount(0, $this->mock->handler);
    }

    /** The API gives up after 1 minute for plays and after 2 minutes for a report. */
    public function testTheTimeLimitsAreAboveTheOnesOfTheApi(): void
    {
        $streams = $this->audd(
            self::page([], 'one'),
            ...self::emptyPages(2),
            ...[self::success(['rows' => []]), new Response(200, self::CSV_HEADERS, 'x')],
        )->streams();
        iterator_to_array($streams->plays());
        $streams->playsPage();
        $streams->report(self::START, self::END);
        $streams->reportFile(self::START, self::END, 'csv');

        $options = array_column($this->mock->history, 'options');
        self::assertSame([90.0, 90.0, 90.0, 150.0, 150.0], array_column($options, 'read_timeout'));
        if (\extension_loaded('curl')) {
            $curl = array_column($options, 'curl');
            self::assertSame([90, 90, 90, 150, 150], array_column($curl, CURLOPT_LOW_SPEED_TIME));
        }
    }

    public function testNoEventsForTheseCalls(): void
    {
        $this->mock = new MockHttp();
        $this->mock->handler->append(
            ...self::emptyPages(2),
            ...[self::success(['rows' => []]), new Response(200, self::CSV_HEADERS, 'x')],
        );
        $events = [];
        $streams = (new AudD(
            apiToken: 't',
            httpClient: $this->mock->buildClient(),
            onEvent: static function (AudDEvent $event) use (&$events): void {
                $events[] = $event;
            },
        ))->streams();
        iterator_to_array($streams->plays());
        $streams->playsPage();
        $streams->report(self::START, self::END);
        $streams->reportFile(self::START, self::END, 'csv');

        self::assertCount(4, $this->mock->history);
        self::assertSame([], $events);
    }

    // ---------------------------------------------------------------- helpers

    /** A client whose requests get these answers, one after another. */
    private function audd(Response|\Throwable|\Closure ...$answers): AudD
    {
        $this->mock = new MockHttp();
        $this->mock->handler->append(...$answers);

        return new AudD(apiToken: 't', backoffFactor: 0.0, httpClient: $this->mock->buildClient());
    }

    /**
     * The form fields of every request that was sent, without the token.
     *
     * @return list<array<string, string>>
     */
    private function asked(string $method): array
    {
        $asked = [];
        foreach ($this->mock->history as ['request' => $request]) {
            self::assertSame("POST https://api.audd.io/{$method}/", "{$request->getMethod()} {$request->getUri()}");
            parse_str((string) $request->getBody(), $fields);
            self::assertSame('t', $fields['api_token'] ?? null);
            unset($fields['api_token']);
            $asked[] = $fields;
        }
        return $asked;
    }

    private static function success(mixed $result): Response
    {
        return MockHttp::jsonResponse(200, ['status' => 'success', 'result' => $result]);
    }

    /** @param list<array<string, mixed>> $plays */
    private static function page(array $plays, ?string $nextCursor): Response
    {
        return self::success(['plays' => $plays, 'next_cursor' => $nextCursor]);
    }

    /** @return list<Response> */
    private static function emptyPages(int $count): array
    {
        return array_fill(0, $count, self::page([], null));
    }
}
