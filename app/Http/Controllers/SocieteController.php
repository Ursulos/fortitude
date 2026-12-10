<?php
declare(strict_types=1);
namespace App\Http\Controllers;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
final class SocieteController extends Controller {
    public function changer(Request $request): RedirectResponse {
        $data=$request->validate(['societe_id'=>['required','integer','exists:societes,id']]);
        $user=$request->user();
        $allowed=$user->acces_groupe!=='aucun'
            ? DB::table('societes')->where('id',$data['societe_id'])->where('actif',1)->exists()
            : DB::table('user_societes')->where('user_id',$user->id)->where('societe_id',$data['societe_id'])->exists();
        abort_unless($allowed,403);
        $request->session()->put('societe_active_id',(int)$data['societe_id']);
        return redirect()->route('tableau-de-bord');
    }
}
