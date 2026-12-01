<?php

namespace App\Http\Controllers\DocumentosVarios;

use App\Http\Controllers\Controller;
use App\Models\DocumentosVarios\DocumentoVario;
use App\Services\DocumentosVarios\DocumentosVariosService;
use Illuminate\Http\Request;

/**
 * Documentos varios del Perfil: autoservicio, siempre del usuario de la sesión. Antes el
 * usuario salía de `id_usuario`/`id_user` del cliente: cualquier sesión del personal listaba,
 * cambiaba o borraba los documentos de otro. Lo que llega con otro usuario se ignora y un `id`
 * ajeno responde 404, igual que uno que no existe.
 */
class DocumentosVariosController extends Controller
{
    public function __construct(
        private DocumentosVariosService $service
    ) {}

    public function obtenerDocumentosPorUsuario(Request $request)
    {
        return $this->apiResponse($this->service->obtenerDocumentosPorUsuario($this->yo($request)));
    }

    public function obtenerDocumentosPorTipo(Request $request)
    {
        $tipo_doc = $request->input('tipo_doc');

        return $this->apiResponse($this->service->obtenerDocumentosPorTipo($tipo_doc, $this->yo($request)));
    }

    public function crearDocumento(Request $request)
    {
        $request->validate([
            'tipo_doc' => 'required|string|max:200',
            'archivo' => 'required|file|max:20480',
        ]);

        $data = ['id_user' => $this->yo($request)] + $request->except(['archivo', 'id_user']);
        $archivo = $request->file('archivo');

        return $this->apiResponse($this->service->crearDocumento($data, $archivo));
    }

    public function actualizarDocumento(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'tipo_doc' => 'sometimes|string|max:200',
            'archivo' => 'nullable|file|max:20480',
        ]);

        $body = $request->except(['archivo', 'id_user']);
        $id = (int) $body['id'];

        if (! $this->esMio($request, $id)) {
            return $this->noEncontrado();
        }

        return $this->apiResponse($this->service->actualizarDocumento($id, $body, $request->file('archivo')));
    }

    public function eliminarDocumento(Request $request)
    {
        $id = (int) $request->input('id');

        if (! $this->esMio($request, $id)) {
            return $this->noEncontrado();
        }

        return $this->apiResponse($this->service->eliminarDocumento($id));
    }

    public function eliminarDocumentosPorUsuario(Request $request)
    {
        return $this->apiResponse($this->service->eliminarDocumentosPorUsuario($this->yo($request)));
    }

    public function eliminarDocumentosPorTipo(Request $request)
    {
        $tipo_doc = $request->input('tipo_doc');

        return $this->apiResponse($this->service->eliminarDocumentosPorTipo($tipo_doc, $this->yo($request)));
    }

    public function contarDocumentosPorTipo(Request $request)
    {
        return $this->apiResponse($this->service->contarDocumentosPorTipo($this->yo($request)));
    }

    private function yo(Request $request): int
    {
        return (int) $request->user()->id_user;
    }

    private function esMio(Request $request, int $id): bool
    {
        return DocumentoVario::whereKey($id)->where('id_user', $this->yo($request))->exists();
    }

    private function noEncontrado()
    {
        return response()->json(['error' => true, 'message' => 'Documento no encontrado.', 'data' => []], 404);
    }
}
