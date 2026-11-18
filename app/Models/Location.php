<?php

namespace App\Models;

use App\Traits\RecycleBin;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Location extends Model
{
    use HasFactory, RecycleBin;

    protected $fillable = [
        'parent_id',
        'name',
        'type',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    // Relationships
    public function parent()
    {
        return $this->belongsTo(Location::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Location::class, 'parent_id');
    }

    public function assets()
    {
        return $this->hasMany(Asset::class);
    }

    // Get full path (Site > Building > Floor > Room)
    public function getFullPathAttribute(): string
    {
        $path = [$this->name];
        $seen = [$this->id];
        $parent = $this->parent;
        
        // Stop at a location that is already in the path. A parent chain that
        // loops back on itself would otherwise never end, and the Locations tab
        // (which builds this path for every location) could no longer load.
        while ($parent && !in_array($parent->id, $seen, true)) {
            $seen[] = $parent->id;
            array_unshift($path, $parent->name);
            $parent = $parent->parent;
        }
        
        return implode(' > ', $path);
    }

    // Check if location can be deleted
    public function canBeDeleted(): bool
    {
        return $this->assets()->count() === 0 && $this->children()->count() === 0;
    }

    // Check if a parent can be assigned without creating a loop: a location
    // cannot sit under itself or under one of its own sub-locations
    public function canHaveParent($parentId): bool
    {
        $seen = [];
        
        // Walk up from the proposed parent. Reaching this location means the
        // proposed parent is this location or one of its descendants. Trashed
        // locations are included because restoring one would bring the loop back.
        while ($parentId) {
            $parentId = (int) $parentId;
            
            if ($parentId === $this->id) {
                return false;
            }
            
            if (in_array($parentId, $seen, true)) {
                break;
            }
            
            $seen[] = $parentId;
            $parentId = static::withTrashed()->whereKey($parentId)->value('parent_id');
        }
        
        return true;
    }

    // Scope for active locations
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    // Scope for root locations (no parent)
    public function scopeRoot($query)
    {
        return $query->whereNull('parent_id');
    }
}
