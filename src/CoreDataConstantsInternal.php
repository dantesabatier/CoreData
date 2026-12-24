<?php

declare(strict_types=1);

/**
 * Created by PhpStorm.
 * User: dante
 * Date: 21/06/20
 * Time: 14:10
 */
namespace Sabatier\CoreData;

/** @var bool Temporarily used to test the functionality of the XML store. */
const SS_COREDATA_DEBUG_XML_STORE = false;
/** @var bool Adds the foreign keys of a schema without checking the rows already stored. A save never bypasses them. */
const SS_COREDATA_DISABLE_FOREIGN_KEY_CHECKS = true;
const SS_COREDATA_USES_RELATIONSHIPS_SORT_DESCRIPTORS = true;
