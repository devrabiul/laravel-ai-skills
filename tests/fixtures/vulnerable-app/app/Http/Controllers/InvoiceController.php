<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class InvoiceController extends Controller
{
    public function show($id)
    {
        return Invoice::findOrFail($id);
    }

    public function search(Request $request)
    {
        $term = $request->input('q');
        return Invoice::whereRaw("number LIKE '%$term%'")
            ->orderBy($request->input('sort'))
            ->get();
    }

    public function store(Request $request)
    {
        return Invoice::create($request->all());
    }

    public function download(Request $request)
    {
        return response()->download(storage_path('app/invoices/' . $request->input('file')));
    }

    public function preview(Request $request)
    {
        return Http::get($request->input('url'))->body();
    }

    public function back(Request $request)
    {
        return redirect($request->input('next'));
    }

    public function import(Request $request)
    {
        $data = unserialize(base64_decode($request->cookie('cart')));
        exec('convert ' . $request->input('file') . ' out.png');
        $request->file('pdf')->storeAs('invoices', $request->file('pdf')->getClientOriginalName());
        return $data;
    }

    public function report()
    {
        return DB::select("select * from invoices where total > " . $_GET['min']);
    }
}
