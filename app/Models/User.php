<?php
declare(strict_types=1);
namespace App\Models;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
final class User extends Authenticatable {
    use Notifiable;
    protected $table='users';
    public $timestamps=false;
    protected $fillable=['nom','email','password_hash','acces_groupe','actif'];
    protected $hidden=['password_hash'];
    public function getAuthPasswordName(): string { return 'password_hash'; }
    public function getAuthPassword(): string { return (string)$this->password_hash; }
}
