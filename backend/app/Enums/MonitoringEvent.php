<?php

namespace App\Enums;

/** What the test page can notice during a monitored assessment. Facts, not verdicts. */
enum MonitoringEvent: string
{
    case LeftPage = 'left_page';
    case FullScreenExit = 'fullscreen_exit';
    case NoFullScreen = 'no_fullscreen';
    case PasteBlocked = 'paste_blocked';
    case CopyBlocked = 'copy_blocked';
    case SuddenText = 'sudden_text';
    case ScreenshotKey = 'screenshot_key';
    case SecondScreen = 'second_screen';
    case OtherWindow = 'other_window';

    /** Events the page reports. Opening the test in another window is noticed by the server. */
    public static function reportable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $e) => $e !== self::OtherWindow));
    }

    public function label(): string
    {
        return match ($this) {
            self::LeftPage => 'Left the test page',
            self::FullScreenExit => 'Left full screen',
            self::NoFullScreen => 'Continued without full screen',
            self::PasteBlocked => 'Tried to paste text (blocked)',
            self::CopyBlocked => 'Tried to copy from the test (blocked)',
            self::SuddenText => 'Text appeared all at once',
            self::ScreenshotKey => 'Pressed the Print Screen key',
            self::SecondScreen => 'More than one screen connected',
            self::OtherWindow => 'Opened the test in another window or device',
        };
    }
}
