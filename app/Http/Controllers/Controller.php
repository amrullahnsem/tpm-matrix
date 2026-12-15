<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /** Go to a page of this site with a notice (msg) or a problem (err) to show on it. */
    protected function goTo(string $path, ?string $msg = null, ?string $err = null, array $query = [])
    {
        $query = array_filter($query + ['msg' => $msg, 'err' => $err], fn ($v) => $v !== null && $v !== '');

        return redirect()->to(url($path).($query ? '?'.http_build_query($query) : ''), 303);
    }

    /** The signed-in person's name, for "assigned by" and "created by". */
    protected function signedInName(): string
    {
        $user = tpm_user() ?? [];

        return (string) (($user['display_name'] ?? '') ?: ($user['username'] ?? ''));
    }
}
