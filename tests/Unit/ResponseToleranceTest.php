<?php

declare(strict_types=1);

namespace AudD\Tests\Unit;

use AudD\AudD;
use AudD\Errors\AudDSerializationException;
use AudD\Models\EnterpriseMatch;
use AudD\Models\RecognitionResult;
use AudD\Models\StreamPlay;
use AudD\Models\StreamPlaysPage;
use AudD\Models\StreamReportRow;
use AudD\Streams;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * A successful API response must never throw (or warn) because a field is
 * absent or arrives as an unexpected type. The enterprise endpoint legitimately
 * returns songs with no `score` (and no `isrc`/`upc`/`label`); recognize/stream
 * responses can carry wrong-typed fields. None of that may break parsing.
 */
final class ResponseToleranceTest extends TestCase
{
    public function testEnterpriseSongWithoutScoreParsesWithNullScore(): void
    {
        $mock = new MockHttp();
        $mock->handler->append(MockHttp::jsonResponse(200, [
            'status' => 'success',
            'result' => [
                [
                    'songs' => [
                        [
                            // No score, no isrc, no upc, no label — all legitimately absent.
                            'artist' => 'Tears For Fears',
                            'title' => 'Everybody Wants To Rule The World',
                            'timecode' => '00:56',
                            'song_link' => 'https://lis.tn/NbkVb',
                        ],
                    ],
                ],
            ],
        ]));

        $audd = new AudD(apiToken: 'test', httpClient: $mock->buildClient());
        $matches = $audd->recognizeEnterprise('https://audd.tech/example.mp3', limit: 1);

        self::assertCount(1, $matches);
        $match = $matches[0];
        self::assertInstanceOf(EnterpriseMatch::class, $match);
        self::assertNull($match->score);
        self::assertNull($match->isrc);
        self::assertNull($match->upc);
        self::assertNull($match->label);
        self::assertSame('Tears For Fears', $match->artist);
        self::assertSame('00:56', $match->timecode);
    }

    public function testEnterpriseSongWithScoreParsesScore(): void
    {
        $mock = new MockHttp();
        $mock->handler->append(MockHttp::jsonResponse(200, [
            'status' => 'success',
            'result' => [
                ['songs' => [['title' => 'X', 'score' => 97]]],
            ],
        ]));

        $audd = new AudD(apiToken: 'test', httpClient: $mock->buildClient());
        $matches = $audd->recognizeEnterprise('https://x.mp3', limit: 1);

        self::assertCount(1, $matches);
        self::assertSame(97, $matches[0]->score);
    }

    public function testRecognizeToleratesWrongTypedFields(): void
    {
        $mock = new MockHttp();
        $mock->handler->append(MockHttp::jsonResponse(200, [
            'status' => 'success',
            'result' => [
                // artist as an array, album as a nested object, audio_id as a
                // non-numeric string: none of these may throw or warn.
                'artist' => ['unexpected' => 'shape'],
                'album' => ['nested' => ['deep' => 1]],
                'audio_id' => 'not-a-number',
                'title' => 'Real Title',
                'timecode' => '00:10',
            ],
        ]));

        $audd = new AudD(apiToken: 'test', httpClient: $mock->buildClient());
        $result = $audd->recognize('https://x.mp3');

        self::assertInstanceOf(RecognitionResult::class, $result);
        self::assertNull($result->artist);
        self::assertNull($result->album);
        self::assertNull($result->audio_id);
        self::assertSame('Real Title', $result->title);
    }

    /** @return iterable<string, array{string}> */
    public static function resultsOfTheWrongKind(): iterable
    {
        yield 'an empty list' => ['[]'];
        yield 'a list without a song' => ['["T"]'];
        yield 'text' => ['"x"'];
        yield 'a number' => ['7'];
        yield 'true' => ['true'];
    }

    /** @dataProvider resultsOfTheWrongKind */
    public function testAResultOfTheWrongKindIsNoMatch(string $result): void
    {
        $mock = new MockHttp();
        $mock->handler->append(new Response(200, [], '{"status":"success","result":' . $result . '}'));

        $audd = new AudD(apiToken: 'test', httpClient: $mock->buildClient());

        self::assertNull($audd->recognize('https://x.mp3'));
    }

    public function testStreamCallbackSongFromYourCatalogHasItsAudioId(): void
    {
        $event = Streams::parseCallback(['result' => ['radio_id' => 7, 'results' => [['audio_id' => '42']]]]);

        self::assertNotNull($event->match);
        self::assertSame(42, $event->match->song->audio_id);
        self::assertArrayNotHasKey('audio_id', $event->match->song->extras);
    }

    /** A field of the wrong type is null (or empty) and costs nothing else. */
    public function testCallbackFieldsOfTheWrongType(): void
    {
        $match = Streams::handleCallback('{"result":{"radio_id":[7],"timestamp":{"a":1},"play_length":[1],"results":[1,null,"x",{"title":7,"score":"85"}]}}')->match;
        self::assertNotNull($match);
        self::assertSame(0, $match->radio_id);
        self::assertNull($match->timestamp);
        self::assertNull($match->play_length);
        self::assertSame('7', $match->song->title);
        self::assertSame(85, $match->song->score);
        self::assertSame([], $match->alternatives);

        $problem = Streams::handleCallback('{"notification":{"radio_id":[3],"stream_running":[1],"notification_code":{"a":1},"notification_message":"can\'t connect"},"time":{"a":1}}')->notification;
        self::assertNotNull($problem);
        self::assertSame(0, $problem->radio_id);
        self::assertNull($problem->stream_running);
        self::assertSame(0, $problem->notification_code);
        self::assertSame("can't connect", $problem->notification_message);
        self::assertNull($problem->time);
    }

    /**
     * A number that doesn't fit an int is null (or 0) and costs nothing else.
     *
     * @dataProvider numbersThatDoNotFit
     */
    public function testCallbackNumbersThatDoNotFit(string $number): void
    {
        $match = Streams::handleCallback(str_replace('#', $number, '{"result":{"radio_id":#,"play_length":#,"results":[{"title":"T","score":#,"audio_id":#}]}}'))->match;
        self::assertNotNull($match);
        self::assertSame(0, $match->radio_id);
        self::assertNull($match->play_length);
        self::assertSame('T', $match->song->title);
        self::assertNull($match->song->score);
        self::assertNull($match->song->audio_id);

        $problem = Streams::handleCallback(str_replace('#', $number, '{"notification":{"radio_id":#,"notification_code":#,"notification_message":"can\'t connect"},"time":#}'))->notification;
        self::assertNotNull($problem);
        self::assertSame(0, $problem->radio_id);
        self::assertSame(0, $problem->notification_code);
        self::assertSame("can't connect", $problem->notification_message);
        self::assertNull($problem->time);
    }

    /** @return iterable<array{string}> */
    public static function numbersThatDoNotFit(): iterable
    {
        yield ['1e19'];
        yield ['-1e19'];
        yield ['1e999'];
        yield ['9223372036854775808'];
        yield ['99999999999999999999'];
        yield ['"1e19"'];
        yield ['"99999999999999999999"'];
    }

    /** @dataProvider notificationsOfTheWrongKind */
    public function testANotificationOfTheWrongKindNeverHidesAResult(string $notification): void
    {
        $event = Streams::handleCallback('{"notification":' . $notification . ',"result":{"results":[{"title":"T"}]}}');

        self::assertSame('T', $event->match?->song->title);
    }

    /** @return iterable<array{string}> */
    public static function notificationsOfTheWrongKind(): iterable
    {
        yield ['null'];
        yield ['"x"'];
        yield ['[]'];
        yield ['[1]'];
    }

    /** @dataProvider bodiesThatAreNoCallback */
    public function testABodyThatIsNoCallbackIsASerializationException(string $body): void
    {
        $this->expectException(AudDSerializationException::class);
        Streams::handleCallback($body);
    }

    /** @return iterable<array{string}> */
    public static function bodiesThatAreNoCallback(): iterable
    {
        foreach (['', 'hello', 'null', '7', '"x"', '[]', '{}', '[1]'] as $body) {
            yield [$body];
        }
        foreach (['null', '[]', '"x"'] as $value) {
            yield ['{"notification":' . $value . '}'];
            yield ['{"result":' . $value . '}'];
        }
        yield ['{"result":{"results":"x"}}'];
        yield ['{"result":{"results":[]}}'];
    }

    public function testStreamCallbackSongWithoutScoreParses(): void
    {
        $event = Streams::parseCallback([
            'result' => [
                'radio_id' => 7,
                'results' => [
                    ['artist' => 'A', 'title' => 'T'],
                ],
            ],
        ]);

        self::assertTrue($event->isMatch());
        self::assertNotNull($event->match);
        self::assertNull($event->match->song->score);
        self::assertSame('A', $event->match->song->artist);
    }

    public function testStoredPlayFieldsOfTheWrongType(): void
    {
        $play = new StreamPlay([
            'play_id' => 5, 'start_time' => '1797762703', 'radio_id' => '7', 'timestamp' => 1, 'play_length' => 'long',
            'results' => ['no song', ['score' => '87', 'artist' => 50, 'title' => ['x']]], 'new_field' => ['a' => 1],
        ]);
        self::assertSame('5', $play->play_id);
        self::assertSame(1797762703, $play->start_time);
        self::assertSame(7, $play->radio_id);
        self::assertSame('1', $play->timestamp);
        self::assertNull($play->play_length);
        self::assertSame(87, $play->song->score);
        self::assertSame('50', $play->song->artist);
        self::assertSame('', $play->song->title);
        self::assertSame([], $play->alternatives);
        self::assertSame(['new_field' => ['a' => 1]], $play->extras);

        $play = new StreamPlay(['play_id' => ['x'], 'start_time' => 'soon', 'results' => 'none']);
        self::assertNull($play->play_id);
        self::assertNull($play->start_time);
        self::assertSame('', $play->song->artist);

        $page = new StreamPlaysPage(['plays' => [], 'next_cursor' => 7, 'new_field' => 1]);
        self::assertSame('7', $page->next_cursor);
        self::assertSame(['new_field' => 1], $page->extras);
    }

    public function testReportRowFieldsOfTheWrongType(): void
    {
        $row = new StreamReportRow([
            'radio_id' => '7', 'date' => 20261220, 'artist' => 50, 'title' => ['x'], 'album' => null, 'label' => true,
            'isrc' => 1, 'upc' => 886447859193, 'audio_id' => '146', 'plays' => '3', 'play_length' => null, 'new_field' => 1,
        ]);
        self::assertSame(7, $row->radio_id);
        self::assertSame('20261220', $row->date);
        self::assertSame(['50', '', '', '1'], [$row->artist, $row->title, $row->album, $row->label]);
        self::assertSame(['1', '886447859193'], [$row->isrc, $row->upc]);
        self::assertSame([146, 3, 0], [$row->audio_id, $row->plays, $row->play_length]);
        self::assertSame(['new_field' => 1], $row->extras);

        $row = new StreamReportRow(['plays' => 'many']);
        self::assertNull($row->radio_id);
        self::assertNull($row->date);
        self::assertNull($row->audio_id);
        self::assertSame(['', '', '', ''], [$row->artist, $row->title, $row->album, $row->label]);
        self::assertSame(['', '', 0, 0], [$row->isrc, $row->upc, $row->plays, $row->play_length]);
    }
}
