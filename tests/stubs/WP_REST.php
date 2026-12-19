<?php

/**
 * Minimal stand-ins for WordPress's WP_REST_Server and WP_REST_Request, with
 * only what the plugin's REST controllers use, so unit tests need no WordPress.
 *
 * @package WHATCLEADS
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, WordPress.Files.FileName

class WP_REST_Server
{

    public const READABLE  = 'GET';
    public const CREATABLE = 'POST';
    public const EDITABLE  = 'POST, PUT, PATCH';
    public const DELETABLE = 'DELETE';
}

class WP_REST_Request
{

    /**
     * @var array<string, mixed>
     */
    private array $params = array();

    public function __construct($method = '', $route = '') {}

    public function set_param($key, $value)
    {
        $this->params[$key] = $value;
    }

    /**
     * Like WordPress: null when the parameter was not sent.
     */
    public function get_param($key)
    {
        return $this->params[$key] ?? null;
    }
}
