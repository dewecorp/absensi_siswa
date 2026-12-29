<?php
// Import modal template
if (!isset($_SESSION)) {
    session_start();
}

if (!isAuthorized(['admin'])) {
    redirect('../login.php');
}

$import_type = isset($_GET['type']) ? $_GET['type'] : (isset($import_type) ? $import_type : '');
$import_kelas_id = isset($selected_kelas_id) ? (int) $selected_kelas_id : 0;
if ($import_kelas_id <= 0 && isset($_GET['kelas_id'])) {
    $import_kelas_id = (int) $_GET['kelas_id'];
}
?>

<!-- Import Modal -->
<div class="modal fade" id="importModal" tabindex="-1" role="dialog" aria-labelledby="importModalLabel" aria-hidden="true" data-kelas-id="<?php echo $import_kelas_id; ?>">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="importModalLabel">Import Data from Excel</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="importForm" method="POST" action="import_handler.php" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="import_type" id="importType" value="<?php echo $import_type; ?>">
                    <input type="hidden" name="import_data" value="1">
                    
                    <div class="form-group">
                        <label for="excel_file">Pilih File Excel</label>
                        <input type="file" class="form-control" id="excel_file" name="excel_file" accept=".xlsx,.xls" required>
                        <small class="form-text text-muted">
                            Format yang didukung: XLS, XLSX<br>
                            Ukuran maksimal file: 5MB<br>
                            <?php if($import_type == 'guru'): ?>
                                Kolom: Nama Guru, NUPTK, Tempat Lahir, Tanggal Lahir, Jenis Kelamin (L/P), Pendidikan, TMT (Tanggal Mulai Tugas), Mengajar Kelas (ID/nama dipisahkan koma), Password.<br>
                                File lama dengan 6 kolom (tanpa Pendidikan) tetap bisa diimpor; pendidikan dikosongkan.<br>
                                Jenis kelamin wajib diisi satu huruf: L atau P. Teks laki-laki/perempuan ditolak.<br>
                                Catatan: Wali kelas diatur di Data Kelas.
                            <?php elseif($import_type == 'siswa'): ?>
                                Kolom yang dibutuhkan: Nama Siswa, NISN, Jenis Kelamin (L/P), Tempat Lahir, Tanggal Lahir (YYYY-MM-DD), Orang Tua/Wali, Kelas ID<br>
                                Template diunduh sesuai kelas yang sedang dipilih (nama file dan Kelas ID mengikuti kelas tersebut).
                            <?php endif; ?>
                        </small>
                    </div>
                    
                    
                    
                    <div id="importProgress" class="progress mb-3" style="display: none;">
                        <div class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%">0%</div>
                    </div>
                    
                    <div id="importResult" class="mt-3" style="display: none;"></div>
                </div>
                <div class="modal-footer bg-whitesmoke br">
                    <?php
                    if ($import_type === 'guru') {
                        $initial_url = "../assets/templates/template_impor_guru.xlsx";
                    } elseif ($import_kelas_id > 0) {
                        $initial_url = "download_template.php?type=siswa&kelas_id=" . $import_kelas_id;
                    } else {
                        $initial_url = "../assets/templates/template_impor_siswa.xlsx";
                    }
                    ?>
                    <a href="<?php echo $initial_url; ?>" id="downloadTemplateLink" class="btn btn-primary">Unduh Template Excel</a>
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-success" id="importSubmitBtn" style="display: none;">Impor Data</button>
                </div>
            </form>
        </div>
    </div>
</div>
