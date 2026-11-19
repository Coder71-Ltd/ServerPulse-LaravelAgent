<?php

return [

    /*
    |--------------------------------------------------------------------------
    | ServerPulse API Configuration
    |--------------------------------------------------------------------------
    |
    | The api_base is the root URL of your ServerPulse API. The agent is
    | identified by the application domain; API keys are generated and kept
    | by ServerPulse and are never supplied to or stored by the agent.
    |
    */

    'api_base' => env('SERVERPULSE_API_BASE', 'https://serverpulse.coder71.com'),

];
