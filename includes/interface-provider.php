<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

interface Provider {
	/**
	 * Tes koneksi cepat (teks saja, tanpa video): memastikan API key, model, dan endpoint bekerja.
	 *
	 * @return array{reply:string,usage:array{in:int,out:int},model:string}
	 * @throws \RuntimeException
	 */
	public function ping(): array;

	/**
	 * @param array  $video      Baris video (video_id, title, ...).
	 * @param string $transcript Transkrip Supadata (sumber isi satu-satunya; boleh kosong hanya di mode melengkapi bahasa).
	 * @param string $feedback   Catatan perbaikan untuk percobaan ulang (mis. artikel terlalu pendek).
	 * @param array  $opts       langs: bahasa keluaran; source: artikel sumber (mode melengkapi bahasa).
	 * @return array{text:string,usage:array{in:int,out:int},model:string}
	 * @throws \RuntimeException
	 */
	public function generate( array $video, string $transcript, string $feedback = '', array $opts = [] ): array;
}
