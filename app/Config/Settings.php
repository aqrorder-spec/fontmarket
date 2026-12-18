<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Settings\Config\Settings as SettingsBase;

class Settings extends SettingsBase
{
    public function __construct()
    {
        parent::__construct();

        if (ENVIRONMENT === 'testing') {
            $this->handlers = ['array'];
        }
    }
}
