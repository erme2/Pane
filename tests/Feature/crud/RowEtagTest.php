<?php

namespace Tests\Feature\crud;

use App\Mappers\AbstractMapper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Tests\TestCase;

/** Pane#285: the CRUD route sends a row ETag and checks `If-Match` on an update. */
class RowEtagTest extends TestCase
{
    use DatabaseTransactions;

    private string $endpoint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authenticateAsAdministrator();
        $this->withCsrfToken();
        $this->endpoint = '/crud/'.AbstractMapper::TABLES['test_table'].'/1';
    }

    private function changed(string $name): array
    {
        $data = self::VALID_TEST_TABLE_RECORD;
        $data['name'] = $name;
        $data['email'] = strtolower(preg_replace('/\W/', '', $name)).'@example.com';

        return $data;
    }

    public function test_a_single_row_read_sends_a_strong_etag_and_a_list_does_not(): void
    {
        $read = $this->get($this->endpoint);
        $read->assertOk();
        $this->assertMatchesRegularExpression('/^"row-[0-9a-f]{32}"$/', $read->headers->get('ETag'));
        $this->assertSame($read->headers->get('ETag'), $this->get($this->endpoint)->headers->get('ETag'));

        $this->assertNull($this->get('/crud/'.AbstractMapper::TABLES['test_table'])->headers->get('ETag'));
    }

    public function test_an_update_with_the_current_etag_works_and_answers_the_new_etag(): void
    {
        $etag = $this->get($this->endpoint)->headers->get('ETag');

        $update = $this->withHeaders(['If-Match' => $etag])->put($this->endpoint, $this->changed('etag first'));

        $update->assertOk();
        $this->assertNotSame($etag, $update->headers->get('ETag'));
        $this->assertSame($update->headers->get('ETag'), $this->get($this->endpoint)->headers->get('ETag'));
    }

    public function test_a_stale_etag_is_refused_with_412_and_nothing_is_written(): void
    {
        $stale = $this->get($this->endpoint)->headers->get('ETag');
        $this->put($this->endpoint, $this->changed('etag winner'))->assertOk();

        $loser = $this->withHeaders(['If-Match' => $stale])->put($this->endpoint, $this->changed('etag loser'));

        $loser->assertStatus(Response::HTTP_PRECONDITION_FAILED);
        $loser->assertJsonPath('data.code', 'version_conflict');
        $this->assertSame('etag winner', $this->get($this->endpoint)->json('data.0.name'));
    }

    public function test_a_malformed_if_match_is_a_400(): void
    {
        $this->withHeaders(['If-Match' => 'not-quoted'])
            ->put($this->endpoint, $this->changed('etag bad'))
            ->assertStatus(Response::HTTP_BAD_REQUEST);
    }

    public function test_an_update_without_if_match_still_works(): void
    {
        $this->put($this->endpoint, $this->changed('etag none'))->assertOk();
    }
}
