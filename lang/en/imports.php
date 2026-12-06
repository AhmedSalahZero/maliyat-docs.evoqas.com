<?php

// Excel import for the settings lists. Column labels match the
// Customers / Suppliers / Owners / Items / Categories screens,
// because the same words are the template's headers.
return [
    'file' => 'file',

    'columns' => [
        'name'           => 'Name',
        'phone'          => 'Phone',
        'type'           => 'Type',
        'kind'           => 'Used for',
        'uom'            => 'Bought as',
        'qty_per_uom'    => 'Units inside',
        'base_unit_name' => 'Base unit',
    ],

    'options' => [
        'vendor'       => 'Vendor',
        'employee'     => 'Employee',
        'trading'      => 'Trading',
        'raw_material' => 'Raw material',
        'product'      => 'Product',
        'expense'      => 'Expenses',
        'equipment'    => 'Equipment & vehicles',
    ],

    'help' => [
        'name'           => 'Must be new. Two rows with the same name are not accepted.',
        'phone'          => 'Optional.',
        'type'           => 'Choose from the list:',
        'kind'           => 'Choose from the list:',
        'uom'            => 'Optional. Saved as Carton if left empty.',
        'qty_per_uom'    => 'Optional. How many base units are inside one. Saved as 1 if left empty.',
        'base_unit_name' => 'Optional. Saved as unit if left empty.',
    ],

    'template' => [
        'data_sheet'          => 'Data',
        'help_sheet'          => 'How to fill',
        'help_column'         => 'Column',
        'help_required'       => 'Required',
        'help_notes'          => 'Notes',
        'yes'                 => 'Yes',
        'no'                  => 'No',
        'pick_from_list'      => 'Please choose a value from the list.',
        'rule_all_or_nothing' => 'The file is saved only if every row is correct. If any row has a problem, nothing is saved and you will see the row number and the reason.',
        'rule_unique'         => 'Names that already exist in the system are not accepted.',
        'rule_max_rows'       => 'Up to :max rows per file.',
    ],

    'errors' => [
        'unreadable'         => 'The file could not be read. Please upload the template as an Excel file.',
        'no_rows'            => 'The file has no rows to import.',
        'too_many_rows'      => 'The file has more than :max rows. Please split it into smaller files.',
        'missing_column'     => 'The ":column" column is missing. Please use the downloaded template.',
        'unknown_column'     => 'The ":column" column is not one of ours, so its data would not be saved. Rename it to one of: :allowed, or delete it.',
        'repeated_column'    => 'The ":column" column appears twice in the file. Keep only one.',
        'cell_error'         => 'This cell shows an Excel error. Type the value itself instead of a formula.',
        'pick_option'        => 'Choose from the list: :options.',
        'duplicate_in_file'  => 'This name is already in row :row of the file.',
        'reserved_name'      => 'The name ":name" is used by the system. Please choose another name.',
        'duplicate_owner'    => 'An owner named ":name" already exists.',
        'duplicate_item'     => 'An item named ":name" already exists.',
        'duplicate_category' => 'A category named ":name" already exists for the same use.',
        'already_running'    => 'A file for this list is still being processed. Please wait for it to finish.',
        'queue_unavailable'  => 'The file could not be queued right now. Please try again in a moment.',
    ],
];
