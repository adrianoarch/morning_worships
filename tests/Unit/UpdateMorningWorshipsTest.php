<?php

namespace Tests\Unit;

use App\Console\Commands\UpdateMorningWorships;
use App\Models\MorningWorship;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class UpdateMorningWorshipsTest extends TestCase
{
    private UpdateMorningWorships $command;

    protected function setUp(): void
    {
        parent::setUp();
        $this->command = new UpdateMorningWorships();
    }

    #[Test]
    public function it_returns_false_when_new_subtitle_has_no_url(): void
    {
        $worship = new MorningWorship(['subtitles_text' => '']);
        $worship->wasRecentlyCreated = true;

        $this->assertFalse($this->command->shouldDownloadSubtitle($worship, null, null));
        $this->assertFalse($this->command->shouldDownloadSubtitle($worship, null, []));
        $this->assertFalse($this->command->shouldDownloadSubtitle($worship, null, ['checksum' => 'abc']));
    }

    #[Test]
    public function it_returns_true_when_worship_was_recently_created(): void
    {
        $subtitle = [
            'url' => 'https://example.com/sub.vtt',
            'checksum' => 'abc123',
            'modifiedDatetime' => '2026-06-18T23:22:14.000Z',
        ];

        $worship = new MorningWorship(['subtitles_text' => 'Already filled']);
        $worship->wasRecentlyCreated = true;

        $this->assertTrue($this->command->shouldDownloadSubtitle($worship, $subtitle, $subtitle));
    }

    #[Test]
    #[DataProvider('blankSubtitlesTextProvider')]
    public function it_returns_true_when_subtitles_text_is_blank(?string $subtitlesText): void
    {
        $subtitle = [
            'url' => 'https://example.com/sub.vtt',
            'checksum' => 'abc123',
            'modifiedDatetime' => '2026-06-18T23:22:14.000Z',
        ];

        $worship = new MorningWorship(['subtitles_text' => $subtitlesText]);
        $worship->wasRecentlyCreated = false;

        $this->assertTrue($this->command->shouldDownloadSubtitle($worship, $subtitle, $subtitle));
    }

    public static function blankSubtitlesTextProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'whitespace only' => ["   \n\t  "],
        ];
    }

    #[Test]
    public function it_returns_true_when_subtitle_metadata_changes_or_previous_is_null(): void
    {
        $base = [
            'url' => 'https://example.com/sub.vtt',
            'checksum' => 'abc123',
            'modifiedDatetime' => '2026-06-18T23:22:14.000Z',
        ];

        $worship = new MorningWorship(['subtitles_text' => 'Texto existente']);
        $worship->wasRecentlyCreated = false;

        $this->assertTrue($this->command->shouldDownloadSubtitle($worship, null, $base));

        $changedUrl = array_merge($base, ['url' => 'https://example.com/sub-v2.vtt']);
        $this->assertTrue($this->command->shouldDownloadSubtitle($worship, $base, $changedUrl));

        $changedChecksum = array_merge($base, ['checksum' => 'def456']);
        $this->assertTrue($this->command->shouldDownloadSubtitle($worship, $base, $changedChecksum));

        $changedModified = array_merge($base, ['modifiedDatetime' => '2026-06-19T10:00:00.000Z']);
        $this->assertTrue($this->command->shouldDownloadSubtitle($worship, $base, $changedModified));
    }

    #[Test]
    public function it_returns_false_when_worship_exists_has_text_and_metadata_matches(): void
    {
        $subtitle = [
            'url' => 'https://example.com/sub.vtt',
            'checksum' => 'abc123',
            'modifiedDatetime' => '2026-06-18T23:22:14.000Z',
        ];

        $worship = new MorningWorship(['subtitles_text' => 'Texto existente']);
        $worship->wasRecentlyCreated = false;

        $this->assertFalse($this->command->shouldDownloadSubtitle($worship, $subtitle, $subtitle));
    }
}
