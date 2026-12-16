<?php

namespace Tests\Feature\Actions;

use App\Actions\DeleteAction;
use App\Actions\ReadAction;
use App\Actions\SaveAction;
use App\Exceptions\SystemException;
use App\Stories\StoryPlot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * A database error must not reach the caller: no SQL, table or column name, and the real error is logged.
 */
class DatabaseErrorAnswerTest extends TestCase
{
    private const MOVED_TABLE = 'test_table_moved_away';

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('ALTER TABLE '.self::TEST_TABLE_NAME.' RENAME TO '.self::MOVED_TABLE);
    }

    protected function tearDown(): void
    {
        DB::statement('ALTER TABLE '.self::MOVED_TABLE.' RENAME TO '.self::TEST_TABLE_NAME);
        parent::tearDown();
    }

    public function test_list_answers_with_a_fixed_message(): void
    {
        $this->assertFixedAnswer('The record could not be read.', fn () => (new ReadAction)->exec(self::TEST_TABLE_NAME, new StoryPlot));
    }

    public function test_read_by_key_answers_with_a_fixed_message(): void
    {
        $this->assertFixedAnswer('The record could not be read.', fn () => (new ReadAction)->exec(self::TEST_TABLE_NAME, new StoryPlot, 1));
    }

    public function test_create_answers_with_a_fixed_message(): void
    {
        $plot = new StoryPlot;
        $plot->requestData['data'] = self::VALID_TEST_TABLE_RECORD;
        $plot->options['is_new_record'] = true;

        $this->assertFixedAnswer('The record could not be saved.', fn () => (new SaveAction)->exec(self::TEST_TABLE_NAME, $plot));
    }

    public function test_update_answers_with_a_fixed_message(): void
    {
        $plot = new StoryPlot;
        $plot->requestData['data'] = self::VALID_TEST_TABLE_RECORD;

        $this->assertFixedAnswer('The record could not be saved.', fn () => (new SaveAction)->exec(self::TEST_TABLE_NAME, $plot, 1));
    }

    public function test_delete_answers_with_a_fixed_message(): void
    {
        $this->assertFixedAnswer('The record could not be deleted.', fn () => (new DeleteAction)->exec(self::TEST_TABLE_NAME, new StoryPlot, 1));
    }

    private function assertFixedAnswer(string $message, callable $run): void
    {
        $log = Log::spy();
        try {
            $run();
            $this->fail('A database error was expected.');
        } catch (SystemException $e) {
            $this->assertSame(SystemException::ERROR_MESSAGE_PREFIX.$message, $e->getMessage());
            $this->assertStringNotContainsStringIgnoringCase('select', $e->getMessage());
            $this->assertStringNotContainsString(self::TEST_TABLE_NAME, $e->getMessage());
            $this->assertStringNotContainsString(self::MOVED_TABLE, $e->getMessage());
        }
        $log->shouldHaveReceived('error');
    }
}
