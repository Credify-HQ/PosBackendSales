<?php

namespace App\Support;

/**
 * The single list of permissions the app understands: what each one is called on
 * screen, which group it belongs to, and which default role starts with it.
 *
 * Add a permission here first. The seeder, the default roles of a new business
 * and the roles screen all read from this list.
 */
class PermissionCatalog
{
    public const GUARD = 'api';

    public const OWNER_ROLE = 'Owner';

    /**
     * Permissions by group: name => [label, description, sensitive?].
     *
     * A sensitive permission lets its holder approve, delete, see money or manage
     * people. Someone who is not the owner can only hand it on if they hold it.
     *
     * @var array<string, array<string, array{0: string, 1: string, 2?: bool}>>
     */
    private const GROUPS = [
        'Sales' => [
            'view sales' => ['View sales', 'See the sales list, receipts and deposits.'],
            'create sales' => ['Make sales', 'Sell at the till and take payments and deposits.'],
            'manage sales' => ['Manage sales', 'Cancel sales and handle sales made by others.', true],
            'override sale price' => ['Change price at the till', 'Sell an item for a different price than its set price.', true],
            'request refund' => ['Request refunds', 'Ask for a refund. Someone else approves it.'],
            'approve refund' => ['Approve refunds', 'Approve or reject refund requests.', true],
            'request quick sale' => ['Request quick sales', 'Suggest a discount on stock close to expiry.'],
            'approve quick sale' => ['Approve quick sales', 'Approve, reject or end quick sale discounts.', true],
        ],
        'Customers' => [
            'view customers' => ['View customers', 'See customers and their history.'],
            'create customers' => ['Add customers', 'Add new customers.'],
            'edit customers' => ['Edit customers', 'Change customer details.'],
            'delete customers' => ['Delete customers', 'Remove customers.', true],
        ],
        'Shifts' => [
            'view user shift' => ['View own shifts', 'See their own shifts only.'],
            'view all shifts' => ['View all shifts', 'See every person\'s shifts.'],
            'create shift' => ['Open a shift', 'Open, pause and resume their own shift.'],
            'close shift' => ['Close a shift', 'Close their own shift and count cash.'],
            'manage shifts' => ['Manage shifts', 'Close other people\'s shifts and settle cash differences.', true],
        ],
        'Products' => [
            'view products' => ['View products', 'See products and prices.'],
            'create products' => ['Add products', 'Add products and import them from a file.'],
            'edit products' => ['Edit products', 'Change product details.'],
            'delete products' => ['Delete products', 'Remove products from the business.', true],
            'manage branch products' => ['Manage branch products', 'Add products to a branch and edit units, stock levels and branch details.'],
            'set branch product selling price' => ['Set branch prices', 'Change selling prices, discounts, pack prices and volume prices at a branch.', true],
            'view categories' => ['View categories', 'See product categories.'],
            'create categories' => ['Add categories', 'Add product categories.'],
            'edit categories' => ['Edit categories', 'Change product categories.'],
            'delete categories' => ['Delete categories', 'Remove product categories.', true],
        ],
        'Stock' => [
            'view inventory' => ['View stock', 'See stock levels and stock history.'],
            'manage inventory' => ['Manage stock', 'Add stock and move it between shelf and store.'],
            'adjust inventory' => ['Adjust stock', 'Correct stock counts.'],
            'view batches' => ['View batches', 'See batches and expiry dates.'],
            'manage batches' => ['Edit batches', 'Change batch numbers, dates and status.'],
            'write off stock' => ['Write off stock', 'Remove damaged or expired stock.'],
            'request shelf store move' => ['Request shelf moves', 'Ask to move stock between shelf and store.'],
            'approve shelf store move' => ['Approve shelf moves', 'Approve shelf and store moves.', true],
            'request stock transfer' => ['Request transfers', 'Ask to send stock to another branch.'],
            'approve stock transfer' => ['Approve transfers', 'Approve stock leaving a branch.', true],
            'accept stock transfer' => ['Receive transfers', 'Accept or refuse stock arriving at a branch.'],
        ],
        'Purchasing' => [
            'manage suppliers' => ['Manage suppliers', 'Add, edit and remove suppliers.'],
            'manage purchase orders' => ['Manage purchase orders', 'Create, submit and cancel purchase orders.'],
            'view grn' => ['View goods received', 'See goods received notes.'],
            'create grn' => ['Receive goods', 'Record goods received and submit them for approval.'],
            'approve grn' => ['Approve goods received', 'Approve goods received, which adds them to stock.', true],
        ],
        'Reports' => [
            'view analytics' => ['View analytics', 'See sales, product and branch performance.', true],
            'view financial reports' => ['View profit and loss', 'See cost, profit and margin.', true],
        ],
        'Branches and devices' => [
            'view-branches' => ['View branches', 'See the branches they work in.'],
            'manage-branches' => ['Manage branches', 'Add, edit and remove branches and create device codes.', true],
            'view device groups' => ['View groups', 'See sections and the devices in them.'],
            'manage device groups' => ['Manage groups', 'Add, edit and remove sections, and edit devices.', true],
            'assign device to group' => ['Assign devices', 'Put devices into sections.'],
            'sync data' => ['Use a till device', 'Lets a till send and receive data.'],
            'manage server sync' => ['Manage server sync', 'Run sync between servers.', true],
        ],
        'Staff and settings' => [
            'manage-users' => ['Manage staff', 'Add, deactivate and remove staff.', true],
            'manage-roles' => ['Manage roles', 'Give roles to staff and change what roles can do.', true],
            'set user password' => ['Reset passwords', 'Set a new password for a staff member.', true],
            'manage-pin-codes' => ['Manage PINs', 'Set and remove staff PINs.', true],
            'use-pin-login' => ['Sign in with a PIN', 'Sign in at the till with a PIN.'],
            'manage-settings' => ['Manage settings', 'Change business settings.', true],
            'view payment methods' => ['View payment methods', 'See the ways customers can pay.'],
            'manage payment methods' => ['Manage payment methods', 'Add, edit and remove payment methods.', true],
        ],
    ];

    /**
     * Names that exist in older roles but that nothing in the app checks (the two price
     * ones belong to product routes whose code is commented out). They are
     * kept so existing roles stay as they are, and marked inactive on the roles screen.
     *
     * @var list<string>
     */
    public const INACTIVE = [
        'update product price', 'update base selling price',
        'view branch analytics', 'export analytics', 'view reports', 'manage transfers',
        'view-reports', 'export-reports', 'open-register', 'close-register', 'manage-cash',
        'create-sales', 'view-sales', 'edit-sales', 'delete-sales', 'refund-sales',
        'create-products', 'view-products', 'edit-products', 'delete-products',
        'manage-inventory', 'view-inventory', 'adjust-inventory',
        'create-customers', 'view-customers', 'edit-customers', 'delete-customers',
    ];

    /** @var list<string> */
    private const CASHIER = [
        'view products', 'view inventory', 'view categories',
        'view sales', 'create sales', 'view customers', 'create customers',
        'view payment methods',
        'view user shift', 'create shift', 'close shift',
        'request refund', 'request quick sale',
        'view-branches', 'use-pin-login', 'sync data',
    ];

    /** @var list<string> */
    private const SUPERVISOR = [
        'view products', 'create products', 'edit products',
        'manage branch products', 'manage inventory', 'view inventory',
        'view categories', 'create categories', 'edit categories',
        'view sales', 'create sales', 'view customers', 'create customers', 'edit customers',
        'view payment methods', 'view analytics',
        'manage shifts', 'view all shifts', 'view user shift', 'create shift', 'close shift',
        'request refund', 'request quick sale',
        'view batches', 'write off stock',
        'view-branches', 'use-pin-login', 'sync data',
    ];

    /** @var list<string> */
    private const STOREKEEPER = [
        'view products', 'create products', 'edit products', 'manage branch products',
        'view inventory', 'manage inventory', 'adjust inventory',
        'view categories', 'create categories',
        'view batches', 'manage batches',
        'request shelf store move', 'request stock transfer', 'accept stock transfer',
        'view grn', 'create grn',
        'write off stock', 'view-branches', 'sync data', 'use-pin-login',
    ];

    /** What a Manager does not start with. Everything else active is granted. */
    private const MANAGER_EXCEPT = [
        'delete products', 'delete categories', 'delete customers', 'use-pin-login',
    ];

    /**
     * Every permission name, active ones first.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return [...self::activeNames(), ...self::INACTIVE];
    }

    /**
     * @return list<string>
     */
    public static function activeNames(): array
    {
        return array_merge(...array_values(array_map('array_keys', self::GROUPS)));
    }

    public static function isSensitive(string $name): bool
    {
        foreach (self::GROUPS as $permissions) {
            if (isset($permissions[$name])) {
                return $permissions[$name][2] ?? false;
            }
        }

        // An unknown name was added outside this list, so treat it with care.
        return ! in_array($name, self::INACTIVE, true);
    }

    /**
     * How a permission is shown on the roles screen.
     *
     * @return array{label: string, description: ?string, group: string, sensitive: bool, active: bool}
     */
    public static function describe(string $name): array
    {
        foreach (self::GROUPS as $group => $permissions) {
            if (isset($permissions[$name])) {
                return [
                    'label' => $permissions[$name][0],
                    'description' => $permissions[$name][1],
                    'group' => $group,
                    'sensitive' => self::isSensitive($name),
                    'active' => true,
                ];
            }
        }

        $inactive = in_array($name, self::INACTIVE, true);

        return [
            'label' => ucfirst(str_replace('-', ' ', $name)),
            'description' => null,
            'group' => 'Other',
            'sensitive' => self::isSensitive($name),
            'active' => ! $inactive,
        ];
    }

    /**
     * The roles every new business starts with.
     *
     * @return array<string, list<string>>
     */
    public static function defaultRoles(): array
    {
        return [
            self::OWNER_ROLE => self::names(),
            'Manager' => array_values(array_diff(self::activeNames(), self::MANAGER_EXCEPT)),
            'Supervisor' => self::SUPERVISOR,
            'Cashier' => self::CASHIER,
            'Storekeeper' => self::STOREKEEPER,
        ];
    }
}
