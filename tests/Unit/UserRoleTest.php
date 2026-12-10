<?php

namespace Tests\Unit;

use App\Enums\UserRole;
use PHPUnit\Framework\TestCase;

class UserRoleTest extends TestCase
{
    public function test_there_are_three_roles(): void
    {
        $this->assertCount(3, UserRole::cases());
    }

    public function test_stored_values(): void
    {
        $this->assertSame('super_admin', UserRole::SuperAdmin->value);
        $this->assertSame('company_admin', UserRole::CompanyAdmin->value);
        $this->assertSame('employee', UserRole::Employee->value);
    }

    public function test_values_lists_every_stored_value(): void
    {
        $this->assertSame(['super_admin', 'company_admin', 'employee'], UserRole::values());
    }

    public function test_labels_are_readable(): void
    {
        $this->assertSame('Super Admin', UserRole::SuperAdmin->label());
        $this->assertSame('Company Admin', UserRole::CompanyAdmin->label());
        $this->assertSame('Employee', UserRole::Employee->label());
    }

    public function test_a_role_can_be_found_from_its_stored_value(): void
    {
        $this->assertSame(UserRole::Employee, UserRole::from('employee'));
        $this->assertNull(UserRole::tryFrom('owner'));
        $this->assertNull(UserRole::tryFrom('ADMIN'));
    }
}
