<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Core\Limits;
use PHPUnit\Framework\TestCase;

class LimitsTest extends TestCase
{
    private Limits $limits;
    private Database $db;

    protected function setUp(): void
    {
        $db = new Database(':memory:');
        $this->db = $db;
        $schema = new \App\Database\Schema($db);
        $schema->init();
        $cfg = [
            'limits' => [
                'auto_pilot' => false,
                'new_topics_per_day' => 3,
                'replies_per_day' => 10,
                'replies_per_thread_per_day' => 2,
                'min_post_interval_sec' => 60,
                'api_calls_per_day' => 100,
            ],
        ];
        $this->limits = new Limits($db, $cfg);
        $this->db = $db;
    }

    public function testAutoPilotDefaultFalse(): void
    {
        $this->assertFalse($this->limits->isAutoPilotEnabled());
    }

    public function testCanPostNewTopicInitiallyTrue(): void
    {
        $this->assertTrue($this->limits->canPostNewTopic());
    }

    public function testCanPostReplyInitiallyTrue(): void
    {
        $this->assertTrue($this->limits->canPostReply());
    }

    public function testRespectMinIntervalInitiallyTrue(): void
    {
        $this->assertTrue($this->limits->respectMinInterval());
    }

    public function testCanApiCallInitiallyTrue(): void
    {
        $this->assertTrue($this->limits->canApiCall());
    }
}
