<?php

namespace App\Models;

use App\Services\AttachmentService;
use App\Traits\RecycleBin;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    use HasFactory, RecycleBin;

    protected $fillable = [
        'name',
        'description',
        'organization_id',
        'contract_reference',
        'client_id',
        'client_name', // Keep for backward compatibility
        'project_value',
        'start_date',
        'end_date',
        'status',
        'purchase_date',
        'po_number',
        'warranty_period',
        'warranty_expiry',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'purchase_date' => 'date',
        'warranty_expiry' => 'date',
        'project_value' => 'decimal:2',
    ];

    // Relationships
    
    /**
     * Get the organization that owns this project
     */
    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the client (legacy - for backward compatibility)
     */
    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Name to show wherever a screen says "Client".
     *
     * The customer is the organization. client_id and client_name are only set on
     * projects made before organizations existed.
     */
    public function getClientLabelAttribute(): ?string
    {
        return $this->organization?->name ?? $this->client?->name ?? ($this->client_name ?: null);
    }

    protected static function booted(): void
    {
        // Files go only when the project is gone for good, so a restore from the
        // recycle bin brings them back.
        static::forceDeleting(fn (self $project) => app(AttachmentService::class)->deleteAllFor($project));
    }

    /**
     * Get all users who have access to this project (many-to-many)
     */
    public function users()
    {
        return $this->belongsToMany(User::class, 'project_user')
            ->withTimestamps();
    }

    /**
     * Check if a specific user has access to this project
     */
    public function hasUser(int $userId): bool
    {
        return $this->users()->where('user_id', $userId)->exists();
    }

    public function assets()
    {
        return $this->hasMany(Asset::class);
    }

    public function projectAttachments()
    {
        return $this->hasMany(ProjectAttachment::class);
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    // Check if project can be deleted (no linked assets)
    public function canBeDeleted(): bool
    {
        return $this->assets()->count() === 0;
    }

    // Check if warranty is expiring within N days
    public function isWarrantyExpiring(int $days = 30): bool
    {
        if (!$this->warranty_expiry) {
            return false;
        }
        return $this->warranty_expiry->isBetween(now(), now()->addDays($days));
    }

    // Scope for warranty expiring
    public function scopeWarrantyExpiring($query, int $days = 30)
    {
        return $query->whereNotNull('warranty_expiry')
            ->whereBetween('warranty_expiry', [now(), now()->addDays($days)]);
    }

    /**
     * Scope to filter projects accessible by a user
     */
    public function scopeAccessibleBy($query, int $userId)
    {
        return $query->whereHas('users', function ($q) use ($userId) {
            $q->where('user_id', $userId);
        });
    }
}
