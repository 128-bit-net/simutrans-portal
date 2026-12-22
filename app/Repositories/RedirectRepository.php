<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Redirect;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class RedirectRepository
{
    public function __construct(public Redirect $model) {}

    public function findOrFailByPath(string $path): Redirect
    {
        // 旧サイトの URL はクエリまで含めて登録されていることがあるので、先に完全一致で探す
        return $this->model->from($path)->first()
            ?? $this->model->from(Str::before($path, '?'))->firstOrFail();
    }

    /**
     * @return Collection<int,Redirect>
     */
    public function findByUser(int $userId): Collection
    {
        return $this->model->where('user_id', $userId)->orderBy('created_at', 'desc')->get();
    }

    /**
     * @param  array{user_id?:number,from:string,to:string}  $data
     */
    public function store(array $data): Redirect
    {
        return $this->model->create($data);
    }

    /**
     * 転送元ごとに転送先を1つにして保存する。
     * 転送先が別の転送の元になっていれば消し、行き来したときに転送が循環しないようにする
     *
     * @param  array{user_id:int,from:string,to:string}  $data
     */
    public function replace(array $data): Redirect
    {
        $this->model->newQuery()->whereIn('from', [$data['from'], $data['to']])->delete();

        return $this->store($data);
    }
}
