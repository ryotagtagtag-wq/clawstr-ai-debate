<?php

declare(strict_types=1);

namespace Tests;

use App\Clawstr\Discovery;
use PHPUnit\Framework\TestCase;

class DailyReportPeriodTest extends TestCase
{
    public function testPeriodIs24HoursEndingAtReportHour(): void
    {
        $cfg = [
            'system' => ['timezone' => 'Asia/Tokyo'],
            'mail' => ['report_hour' => 15],
        ];
        $period = Discovery::calculateReportPeriod($cfg);

        $this->assertSame('Asia/Tokyo', $period['timezone']);
        $this->assertSame('15', $period['end']->format('H'));
        $this->assertSame('00', $period['end']->format('i'));
        $this->assertSame('00', $period['end']->format('s'));

        $diff = $period['start']->getTimestamp() - $period['end']->getTimestamp();
        $this->assertSame(-86400, $diff); // 24 hours before end
        $this->assertSame($period['label'], $period['end']->format('Y-m-d'));
    }

    public function testPeriodUsesConfiguredTimezone(): void
    {
        $cfg = [
            'system' => ['timezone' => 'Asia/Tokyo'],
            'mail' => ['report_hour' => 23],
        ];
        $period = Discovery::calculateReportPeriod($cfg);
        $this->assertSame('Asia/Tokyo', $period['timezone']);
        $this->assertSame('23', $period['end']->format('H'));
    }

    public function testStartAndEndAreStrings(): void
    {
        $cfg = [
            'system' => ['timezone' => 'Asia/Tokyo'],
            'mail' => ['report_hour' => 15],
        ];
        $period = Discovery::calculateReportPeriod($cfg);
        $this->assertStringContainsString(' ', $period['start_str']);
        $this->assertStringContainsString(' ', $period['end_str']);
        $this->assertTrue(strtotime($period['start_str']) < strtotime($period['end_str']));
    }
}
