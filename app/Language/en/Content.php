<?php

// What the content API says when a request cannot be answered.
return [
    'numberInvalid'  => 'The parameter {name} must be a whole number from {min} to {max}.',
    'statusInvalid'  => 'The parameter status must be one of: {values}.',
    'sortInvalid'    => 'The parameter sort must be a field id, with a minus in front for descending order.',
    'sortNotIndexed' => 'The field {field} cannot be sorted on. Use one of: {indexed}.',
    'filterInvalid'  => 'The parameter filter must be written as filter[field][operator]=value.',
    'listInvalid'    => 'The parameter {name} must be a list of field ids separated by commas.',
    'unknownField'   => 'The parameter {name} names {field}, which is not available here. Use one of: {fields}.',
    'modelNotFound'  => 'There is no such model.',
    'entryNotFound'  => 'There is no such entry.',
    'noSlugField'    => 'This model has no slug field, so entries cannot be found by a slug.',
    'slugNotIndexed' => 'The slug field of this model is not indexed yet, so entries cannot be found by a slug.',
    'draftNotAllowed' => 'This caller may not read entries that are not published.',
    'notAllowed'     => 'This account or token cannot read content.',
];
