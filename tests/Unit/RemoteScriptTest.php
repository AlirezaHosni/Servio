<?php

namespace Tests\Unit;

use App\Services\Ssh\RemoteScript;
use PHPUnit\Framework\TestCase;

class RemoteScriptTest extends TestCase
{
    public function test_any_script_round_trips_exactly(): void
    {
        $nasty = "echo 'single' \"double\" \$HOME `whoami` \$(id)\n; rm -rf /tmp/x && echo 'it''s'\n";

        $command = RemoteScript::command($nasty);

        preg_match("/^printf '%s' '([^']*)' \| base64 -d \| bash -s$/", $command, $m);
        $this->assertSame(RemoteScript::normalize($nasty), base64_decode($m[1]));
    }

    public function test_the_payload_cannot_break_out_of_its_quotes(): void
    {
        $command = RemoteScript::command("'; rm -rf / #");

        // Only base64 characters between the single quotes: no quote, $, `, ; or newline.
        $this->assertMatchesRegularExpression("/^printf '%s' '[A-Za-z0-9+\/=]+' \| base64 -d \| bash -s$/", $command);
    }

    public function test_windows_line_endings_are_normalized(): void
    {
        $this->assertSame("apt update\napt upgrade -y\n", RemoteScript::normalize("apt update\r\napt upgrade -y\r\n"));
    }
}
