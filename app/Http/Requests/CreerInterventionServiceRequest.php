<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\TicketService;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class CreerInterventionServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');
        return $ticket instanceof TicketService && Gate::allows('update', $ticket);
    }

    public function rules(): array
    {
        return [
            'date_prevue' => ['required', 'date_format:Y-m-d\TH:i'],
            'technicien_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('actif', 1)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $id = $this->input('technicien_id');
            if ($id === null || $id === '' || $validator->errors()->has('technicien_id')) {
                return;
            }
            if (!DB::table('user_societes')->where('societe_id', SocieteActive::id($this->user()))
                ->where('user_id', $id)->exists()) {
                $validator->errors()->add('technicien_id', 'L’intervenant doit être membre de la même société.');
            }
        });
    }
}
