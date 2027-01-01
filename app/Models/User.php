<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_SALES = 'sales';

    public const ROLE_WAREHOUSE = 'warehouse';

    public const ROLE_SUPPORT = 'support';

    public const AREA_ADMIN = 'administracion';

    public const AREA_SALES = 'ventas';

    public const AREA_WAREHOUSE = 'almacen';

    public const AREA_SUPPORT = 'soporte';

    /**
     * Matriz declarativa de módulos habilitados por rol.
     *
     * @var array<string, list<string>>
     */
    public const ROLE_MODULES = [
        self::ROLE_ADMIN => [
            'dashboard',
            'products',
            'orders',
            'reports',
            'customers',
            'crm',
            'settings',
            'team',
            'integrations',
        ],
        self::ROLE_SALES => [
            'dashboard',
            'products',
            'orders',
            'customers',
        ],
        self::ROLE_WAREHOUSE => [
            'dashboard',
            'products',
            'orders',
            'customers',
        ],
        self::ROLE_SUPPORT => [
            'dashboard',
            'orders',
            'customers',
        ],
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'area',
        'is_active',
        'available_for_crm',
        'last_assigned_crm_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'available_for_crm' => 'boolean',
            'last_assigned_crm_at' => 'datetime',
        ];
    }

    public function assignedConversations(): HasMany
    {
        return $this->hasMany(WhatsAppConversation::class, 'assigned_user_id');
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class, 'user_id');
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function hasRole(string ...$roles): bool
    {
        if ($this->is_active === false || ! is_string($this->role)) {
            return false;
        }

        return in_array($this->role, $roles, true);
    }

    public function canRefundOrders(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN);
    }

    public function canConfirmCashPayments(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN, self::ROLE_SALES);
    }

    public function canManagePaquetexpressGuides(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN, self::ROLE_WAREHOUSE);
    }

    /**
     * @return list<string>
     */
    public function allowedModules(): array
    {
        if (! is_string($this->role) || ! array_key_exists($this->role, self::ROLE_MODULES)) {
            return [];
        }

        $modules = self::ROLE_MODULES[$this->role];

        if (($this->isAdmin() || (bool) $this->available_for_crm) && ! in_array('crm', $modules, true)) {
            $modules[] = 'crm';
        }

        return $modules;
    }

    public function canAccessModule(string $module): bool
    {
        if ($this->is_active === false) {
            return false;
        }

        return in_array($module, $this->allowedModules(), true);
    }

    public function roleLabel(): string
    {
        return is_string($this->role) ? (self::roleOptions()[$this->role] ?? 'Sin rol asignado') : 'Sin rol asignado';
    }

    public function areaLabel(): string
    {
        return is_string($this->area) ? (self::areaOptions()[$this->area] ?? 'Sin área asignada') : 'Sin área asignada';
    }

    /**
     * @return array<string, string>
     */
    public static function roleOptions(): array
    {
        return [
            self::ROLE_ADMIN => 'Administrador',
            self::ROLE_SALES => 'Ventas / Mostrador',
            self::ROLE_WAREHOUSE => 'Almacén / Envíos',
            self::ROLE_SUPPORT => 'Soporte / Garantías',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function areaOptions(): array
    {
        return [
            self::AREA_ADMIN => 'Administración',
            self::AREA_SALES => 'Ventas / Mostrador',
            self::AREA_WAREHOUSE => 'Almacén / Envíos',
            self::AREA_SUPPORT => 'Soporte / Garantías',
        ];
    }

    public static function defaultAreaForRole(string $role): string
    {
        return match ($role) {
            self::ROLE_SALES => self::AREA_SALES,
            self::ROLE_WAREHOUSE => self::AREA_WAREHOUSE,
            self::ROLE_SUPPORT => self::AREA_SUPPORT,
            default => self::AREA_ADMIN,
        };
    }
}
