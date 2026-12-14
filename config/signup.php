<?php

return [
    /*
    | The shared demo institute that "Use preload data" drops a new user into (see SignupApiController::provisionPreloadUser).
    | Defaults are the ids the old Blade sign-up hard-coded.
    */
    'preload_sub_institute_id' => (int) env('SIGNUP_PRELOAD_SUB_INSTITUTE_ID', 1),
    'preload_client_id' => (int) env('SIGNUP_PRELOAD_CLIENT_ID', 11),
];
