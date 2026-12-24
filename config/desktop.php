<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Desktop edition
    |--------------------------------------------------------------------------
    |
    | One person's LineLedger, packaged with NativePHP and running on their own
    | computer: email and password are the only way in, everyone signs in again
    | each time the app opens, and a lost password is reset with a recovery code,
    | because there is no mail server to send a link.
    |
    | The packaged app sets NATIVEPHP_RUNNING itself. LINELEDGER_DESKTOP turns the
    | same behaviour on without the shell, for tests. A server sets neither.
    |
    */

    'enabled' => filter_var(env('LINELEDGER_DESKTOP', env('NATIVEPHP_RUNNING', false)), FILTER_VALIDATE_BOOL),

    /* The desktop build, which has its own number: 1.6.0-alpha.1 packages LineLedger 1.6.0. */
    'version' => is_file(base_path('desktop/VERSION')) ? trim((string) file_get_contents(base_path('desktop/VERSION'))) : null,

    /*
    |--------------------------------------------------------------------------
    | Update feed
    |--------------------------------------------------------------------------
    |
    | The public HTTPS folder the app looks in for new versions. Without one,
    | About says that this build can't update itself.
    |
    */

    'update_url' => env('DESKTOP_UPDATE_URL'),

    /* Where About sends people for a new version to install by hand. */
    'download_url' => env('DESKTOP_DOWNLOAD_URL', 'https://github.com/lineledger/lineledger/blob/next/README.md#desktop-app-alpha'),

    /* Everything of the user's: the database, attachments, app.key and the copies made before each update. */
    'data_path' => env('NATIVEPHP_USER_DATA_PATH'),

];
