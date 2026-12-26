<?php

// Test company and users for the browser trials. Local test database only.

use App\Models\Category;
use App\Models\Company;
use App\Models\User;
use App\Models\Vendor;
use App\Services\JournalService;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! str_contains((string) DB::connection()->getDatabaseName(), '_test')) {
    exit("Not a test database\n");
}

$company = Company::factory()->create(['name' => 'Trial Company', 'currency' => 'EGP', 'business_types' => ['trading', 'production'], 'trial_ends_at' => null]);
app(JournalService::class)->seedChartOfAccounts($company);
Category::seedDefaults($company->id);
User::factory()->companyAdmin($company)->create(['email' => 'admin@example.test']);
User::factory()->create(['email' => 'member@example.test', 'company_id' => $company->id, 'role' => 'member']);
echo "Seeded\n";
