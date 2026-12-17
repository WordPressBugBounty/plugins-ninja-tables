<?php

namespace NinjaTables\App\Hooks\Handlers;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\Framework\Foundation\Application;
use NinjaTables\Database\DBMigrator;

class ActivationHandler
{
    protected $app = null;

    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    public function handle($networkWide = false)
    {
        DBMigrator::run($networkWide);

        // The next visit to Ninja Tables opens #/onboarding (AdminMenuHandler::maybeOpenOnboarding)
        update_option('ninja_tables_do_activation_redirect', 1, false);
    }
}
