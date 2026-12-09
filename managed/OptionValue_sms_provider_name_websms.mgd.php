<?php

// The SMS provider type (sms_provider_name). Core loads the provider class
// websms_provider from the value.
return [
  [
    'name' => 'OptionValue_sms_provider_name_websms',
    'entity' => 'OptionValue',
    'cleanup' => 'always',
    'update' => 'always',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'sms_provider_name',
        'name' => 'websms',
        'label' => 'websms',
        'value' => 'websms.provider',
        'is_active' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
];
