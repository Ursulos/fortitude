<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\SlaOperations029;
use Illuminate\Foundation\Http\FormRequest;

final class ConfigurerSla029Request extends FormRequest
{
    public function authorize(): bool
    {
        return SlaOperations029::peutConfigurer($this->user());
    }

    public function rules(): array
    {
        $r = [];
        foreach (array_keys(SlaOperations029::PRIORITES) as $p) {
            $r['sla.'.$p.'.prise_en_charge'] = ['required', 'integer', 'between:1,720'];
            $r['sla.'.$p.'.resolution'] = ['required', 'integer', 'between:1,8760'];
        }
        return $r + ['sla' => ['required', 'array']];
    }
}
