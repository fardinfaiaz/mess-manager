<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepairTicketUpdate extends Model
{
    protected $fillable = ['repair_ticket_id', 'user_id', 'status', 'note'];

    public function ticket()
    {
        return $this->belongsTo(RepairTicket::class, 'repair_ticket_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return RepairTicket::STATUSES[$this->status] ?? ucfirst($this->status);
    }
}
