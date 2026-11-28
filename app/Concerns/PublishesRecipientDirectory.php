<?php

namespace App\Concerns;

use App\Services\RecipientDirectory;

trait PublishesRecipientDirectory
{
    /**
     * Publish address changes to the receiving Worker right away; a failure is reported, never fatal.
     *
     * @return array{status:string, last_error:?string}
     */
    protected function publishDirectory(): array
    {
        $status = app(RecipientDirectory::class)->sync();

        return ['status' => $status['status'], 'last_error' => $status['last_error']];
    }
}
