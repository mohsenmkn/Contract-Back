<?php

namespace Modules\Party\App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractorDocument extends Model
{
    protected $fillable = ['party_id', 'signature_certificate_path', 'signature_image_path'];
    protected $hidden = ['signature_certificate_path', 'signature_image_path'];

    public function party()
    {
        return $this->belongsTo(Party::class);
    }
}
