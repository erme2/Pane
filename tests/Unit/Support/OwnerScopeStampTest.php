<?php

namespace Tests\Unit\Support;

use App\Support\Maps\OwnerScope;
use Tests\TestCase;

/**
 * The owner rule's `stamp` (Pane#305): a new row's owner column comes from the session, whatever the client sent.
 * Without `stamp` or `member_of` the data is left as sent, so the create check still needs the user's own uuid.
 */
class OwnerScopeStampTest extends TestCase
{
    private const USER = '11111111-1111-4111-8111-111111111111';

    private const OTHER = '22222222-2222-4222-8222-222222222222';

    public function test_stamp_sets_the_owner_when_it_is_missing_or_names_someone_else(): void
    {
        $scope = new OwnerScope('membership_id', self::USER, null, true);

        $this->assertSame(['enabled' => true, 'membership_id' => self::USER], $scope->withStamp(['enabled' => true]));
        $this->assertSame(['membership_id' => self::USER, 'enabled' => true], $scope->withStamp(['membership_id' => self::OTHER, 'enabled' => true]));
        $scope->assertCanCreate($scope->withStamp(['enabled' => true]));
    }

    public function test_without_stamp_the_data_is_left_as_sent_and_the_create_check_refuses_it(): void
    {
        $scope = new OwnerScope('membership_id', self::USER);

        $this->assertSame(['enabled' => true], $scope->withStamp(['enabled' => true]));
        $this->assertSame(['membership_id' => self::OTHER], $scope->withStamp(['membership_id' => self::OTHER]));

        $this->expectExceptionMessage('A row must belong to you');
        $scope->assertCanCreate($scope->withStamp(['enabled' => true]));
    }

    public function test_stamp_does_not_let_an_update_give_the_row_away(): void
    {
        $scope = new OwnerScope('membership_id', self::USER, null, true);

        $this->expectExceptionMessage('A row cannot be given to another user');
        $scope->assertCanUpdate(['membership_id' => self::OTHER], null);
    }
}
