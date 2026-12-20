<?php

namespace PsMonei\Service\Agent;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * An agent's address in a country that asks for a national ID number
 * (need_identification_number, ES on stock PrestaShop). No agent sends one, and
 * one is never invented, so the address is saved without it and the order gets a
 * note. Every other field is validated as core does.
 */
class AddressWithoutIdNumber extends \Address
{
    public function validateField($field, $value, $id_lang = null, $skip = [], $human_errors = false)
    {
        if ($field === 'dni' && \Tools::isEmpty($value)) {
            return true;
        }

        return parent::validateField($field, $value, $id_lang, $skip, $human_errors);
    }

    public function clearCache($all = false)
    {
        parent::clearCache($all);
        // ObjectModel caches a row per class name, and core reads this row as an
        // \Address: without this, pricing later in the request reads the old postcode.
        if ($this->id) {
            \Cache::clean('objectmodel_Address_' . (int) $this->id . '_*');
        }
    }
}
