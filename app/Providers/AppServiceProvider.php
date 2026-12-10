<?php

namespace App\Providers;

use App\Listeners\RecordSuccessfulLogin;
use App\Services\UserLoginFrequencyService;
use App\Support\EmailStyles;
use App\Support\PasswordRules;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UserLoginFrequencyService::class);
        $this->app->scoped(\App\Support\PaymentMethodHistory::class);
    }

    public function boot(): void
    {
        Event::listen(Login::class, RecordSuccessfulLogin::class);

        // Keep the payment method a money record had before an edit
        // changed it, for JournalService::walletAccountFor().
        foreach ([
            \App\Models\Payment::class          => 'method',
            \App\Models\Custody::class          => 'method',
            \App\Models\OwnerTransaction::class => 'method',
            \App\Models\SaleReturn::class       => 'refund_method',
            \App\Models\PurchaseReturn::class   => 'refund_method',
        ] as $model => $column) {
            $model::updating(function ($record) use ($column) {
                if ($record->isDirty($column)) {
                    app(\App\Support\PaymentMethodHistory::class)->remember($record, $record->getOriginal($column));
                }
            });
        }

        Vite::prefetch(concurrency: 3);

        if (app()->isProduction()) {
            URL::forceScheme('https');
        }

        Password::defaults(fn () => PasswordRules::defaults());

        // Report exports and Excel uploads are heavy: each makes the
        // server build or read a large file. A cap per person keeps one
        // user (a stuck button, a script) from slowing everyone down.
        // Normal use never comes near it. The limits can be changed with
        // config('app.export_limit_per_minute') / ('app.import_limit_per_minute').
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(
            (int) config('app.export_limit_per_minute', 20)
        )->by('exports:'.($request->user()?->id ?: $request->ip())));

        RateLimiter::for('imports', fn (Request $request) => Limit::perMinute(
            (int) config('app.import_limit_per_minute', 6)
        )->by('imports:'.($request->user()?->id ?: $request->ip())));

        // Every email view gets the inline style map as $s.
        //
        // Shared rather than defined in the layout because Blade
        // renders a @section BEFORE the layout that wraps it, so a
        // variable declared in the layout is not visible to the
        // content template — they would each need their own copy,
        // and two copies of a design drift. See EmailStyles for why
        // the styles have to be inline at all.
        View::composer('emails.*', function ($view) {
            $locale = $view->getData()['locale'] ?? app()->getLocale();

            $view->with('s', EmailStyles::for($locale));
        });
    }
}