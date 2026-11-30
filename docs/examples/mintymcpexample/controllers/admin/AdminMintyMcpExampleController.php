<?php

declare(strict_types=1);

use MintyMcpExample\BannerSettings;

/**
 * "Advanced Parameters > Shop banner": the page employees use without Claude, and the tab whose
 * "update" permission the right mintymcpexample.banner.update is bound to.
 */
class AdminMintyMcpExampleController extends ModuleAdminController
{
    public function __construct()
    {
        $this->bootstrap = true;
        parent::__construct();

        $this->fields_options = [
            'banner' => [
                'title' => $this->trans('Shop banner', [], 'Modules.Mintymcpexample.Admin'),
                'fields' => [
                    BannerSettings::KEY => [
                        'title' => $this->trans('Message', [], 'Modules.Mintymcpexample.Admin'),
                        'type' => 'text',
                        'validation' => 'isCleanHtml',
                        'size' => BannerSettings::MAX_LENGTH,
                    ],
                ],
                'submit' => ['title' => $this->trans('Save', [], 'Admin.Actions')],
            ],
        ];
    }
}
