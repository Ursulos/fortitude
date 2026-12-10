<?php
declare(strict_types=1);
namespace App\Http\Controllers;
use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\View\View;
final class ClientController extends Controller {
    public function index(Request $request): View {
        $q=trim((string)$request->query('q',''));
        $clients=Client::query()->when($q!=='',fn($builder)=>$builder->where(
            fn($sub)=>$sub->where('nom','like','%'.$q.'%')->orWhere('code','like','%'.$q.'%')
        ))->orderBy('nom')->paginate(20)->withQueryString();
        return view('clients.index',compact('clients','q'));
    }
    public function show(Client $client): View { return view('clients.show',compact('client')); }
}
