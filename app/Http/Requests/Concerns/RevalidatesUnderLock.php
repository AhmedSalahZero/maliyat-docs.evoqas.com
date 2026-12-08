<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Runs a form request's checks a second time, inside CompanyLock
 * (audit F8). The first run happened before the lock, so a request
 * saved by somebody else in between was not counted; this run sees
 * it, and refuses with the same messages as the form.
 *
 * The models from the URL (the sale, the payment...) are read again
 * first, so the checks and the controller both work on what is in
 * the database now.
 */
trait RevalidatesUnderLock
{
    public function revalidateUnderLock(): void
    {
        foreach ((array) $this->route()?->parameters() as $parameter) {
            if ($parameter instanceof Model && $parameter->exists) {
                $parameter->refresh();
            }
        }

        $validator = $this->createDefaultValidator($this->container->make(ValidationFactory::class));

        if (method_exists($this, 'withValidator')) {
            $this->withValidator($validator);
        }

        $validator->validate();
    }
}
