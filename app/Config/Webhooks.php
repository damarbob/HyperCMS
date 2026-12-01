<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Webhooks extends BaseConfig
{
    /**
     * Whether a webhook may call an address on a private network, which a site whose receiver is on the same network needs.
     * Turn it on with `webhooks.allowPrivate = true` in `.env`. While it is on, anyone who may manage webhooks can make the
     * server call an address on its own network.
     */
    public bool $allowPrivate = false;
}
