<?php

/*
|--------------------------------------------------------------------------
| Organization backup and restore
|--------------------------------------------------------------------------
|
| A backup carries the users who worked in the organization (users.json).
| Restoring it attributes their work to people on this server:
|
|   'instance'  (default) the person restoring and the people who already share an
|               organization with them, by verified email. Everyone else is
|               treated as unmatched, whether or not they have an account.
|               A restore from the command line (backup:import) or by a site
|               admin matches any verified user on this server.
|   'restorer'  only the person restoring, by their own email, however the
|               restore is started. Everyone else in the backup is attributed
|               to them, as an unmatched user always is, and has to be
|               invited to the copy.
|
| See App\Services\Restore\UserRemapBuilder.
|
*/

return [

    'restore_user_matching' => env('RESTORE_USER_MATCHING', 'instance'),

    /*
    |--------------------------------------------------------------------------
    | Limits on what a restore may unpack
    |--------------------------------------------------------------------------
    |
    | Anyone who can sign in can upload a ZIP to restore, and a small one can
    | unpack to fill the disk. A bundle may unpack to this many megabytes, or to
    | 20 times its own size if that is more (so a large backup of mostly PDFs
    | still restores from the command line), and hold this many files.
    |
    */

    'restore_max_unpacked_mb' => (int) env('RESTORE_MAX_UNPACKED_MB', 2048),

    'restore_max_entries' => (int) env('RESTORE_MAX_ENTRIES', 200000),

    /*
    |--------------------------------------------------------------------------
    | How often one person may restore or back up
    |--------------------------------------------------------------------------
    |
    | Uploads to restore per person per hour, and backups made per organization
    | per day. Either also waits for the one before it to finish. 0 is no limit.
    |
    */

    'restores_per_hour' => (int) env('RESTORES_PER_HOUR', 10),

    'exports_per_day' => (int) env('BACKUPS_PER_DAY', 20),

    /*
    | Days an uploaded bundle is kept after its restore ended or was abandoned
    | (`backups:prune-expired`). A bundle whose restore finished goes at once.
    */

    'restore_upload_retention_days' => (int) env('RESTORE_UPLOAD_RETENTION_DAYS', 7),

];
