<?php

namespace App\Http\Controllers;

abstract class Controller
{
    protected function spreadsheetFailure(string $title, string $message, string $type = 'error', ?string $adminMessage = null)
    {
        if (session('user_role') === 'admin') {
            return redirect()->route('settings.index')->with($type, $adminMessage ?? $message);
        }

        return response()->view('main.spreadsheet-error', [
            'title' => $title,
            'message' => $message,
            'type' => $type,
        ], 503);
    }
}
