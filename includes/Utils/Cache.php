<?php
namespace Baltmu\Utils;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thin wrapper around the WordPress options API.
 *
 * Earlier versions kept a second copy of options in the object cache, which could go
 * stale when an option was changed outside this class. WordPress core already caches
 * options, so these methods now call the options API directly. The method names are kept
 * for compatibility with existing callers and add-ons.
 */
class Cache
{
    /**
     * Get an option.
     *
     * @param string $option  Option name.
     * @param mixed  $default Default value.
     * @return mixed
     */
    public static function get_option($option, $default = false)
    {
        return get_option($option, $default);
    }

    /**
     * Delete an option.
     *
     * @param string $option Option name.
     * @return bool
     */
    public static function delete_option($option)
    {
        return delete_option($option);
    }

    /**
     * Update an option.
     *
     * @param string $option Option name.
     * @param mixed  $value  Value.
     * @return bool
     */
    public static function update_option($option, $value)
    {
        return update_option($option, $value);
    }
}
