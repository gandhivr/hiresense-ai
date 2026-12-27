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
    case PrintBlocked = 'print_blocked';
    case CameraOn = 'camera_on';
    case CameraOff = 'camera_off';
    case CameraUnchecked = 'camera_unchecked';
    case PhoneSeen = 'phone_seen';
    case PhoneDisputed = 'phone_disputed';
    case SecondPerson = 'second_person';
    case NobodySeen = 'nobody_seen';

    /** Events the page reports. Opening the test in another window is noticed by the server. */
    public static function reportable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $e) => $e !== self::OtherWindow));
    }

    /** Facts from the camera. They are kept only when the invitation said the camera is used. */
    public function needsCamera(): bool
    {
        return match ($this) {
            self::CameraOn, self::CameraOff, self::CameraUnchecked, self::PhoneSeen,
            self::PhoneDisputed, self::SecondPerson, self::NobodySeen => true,
            default => false,
        };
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
            self::PrintBlocked => 'Tried to print the test (blocked)',
            self::CameraOn => 'Camera turned on',
            self::CameraOff => 'Camera was off (questions covered)',
            self::CameraUnchecked => 'Camera on, but the page couldn’t check the picture',
            self::PhoneSeen => 'A phone seemed to be in view',
            self::PhoneDisputed => 'Said it wasn’t a phone and went on',
            self::SecondPerson => 'More than one person seemed to be in view',
            self::NobodySeen => 'Nobody seemed to be in view',
        };
    }
}
