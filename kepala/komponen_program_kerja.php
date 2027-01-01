<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/program_kerja_master.php';
require_once '../config/program_kerja_rkjm.php';

if (session_status() == PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin','kepala_madrasah'])) redirect('../login.php');

$user_level = getUserLevel();
$page_title = 'Komponen Program Kerja';

$school_profile = getSchoolProfile($pdo);
$tahun_ajaran = $school_profile['tahun_ajaran'] ?? date('Y').'/'.(date('Y')+1);
ensureTbJabatanMaster($pdo);
prokerEnsureMaster($pdo);
prokerRkjmEnsureSchema($pdo);
require_once '../config/status_otomatis.php';
statusAutoSyncSemua($pdo);
// Lengkapi evaluasi & tindak lanjut komponen tertaut RKJM dari monitoring (tanpa menimpa isian manual).
prokerRkjmIsiEvaluasiMonitoring($pdo);

$komponen_list = prokerGetKomponenList($pdo);
$_komponen_master_by_nomor = [];
try {
 $rowsK2=$pdo->query("SELECT id_komponen, nomor, nama, ruang, status FROM tb_program_kerja_master_komponen ORDER BY nomor ASC")->fetchAll(PDO::FETCH_ASSOC);
 foreach($rowsK2 as $r){ $_komponen_master_by_nomor[(int)$r['nomor']] = ['id_komponen'=>(int)$r['id_komponen'],'nama'=>$r['nama'],'ruang'=>$r['ruang'],'status'=>$r['status']]; }
} catch(Throwable $e){ $_komponen_master_by_nomor=[]; }

$matriks = prokerGetMatriks($pdo);
try {
 $pdo->exec("CREATE TABLE IF NOT EXISTS tb_program_kerja (
  id INT PRIMARY KEY AUTO_INCREMENT,
  komponen TINYINT NOT NULL,
  program VARCHAR(255) NOT NULL,
  kegiatan TEXT NOT NULL,
  tujuan TEXT,
  indikator TEXT,
  target VARCHAR(255),
  waktu_mulai DATE NULL,
  waktu_selesai DATE NULL,
  penanggung_jawab VARCHAR(255),
  anggaran DECIMAL(15,2) DEFAULT 0,
  sumber_dana VARCHAR(255),
  bukti VARCHAR(255) NULL,
  evaluasi TEXT,
  tindak_lanjut TEXT,
  status VARCHAR(20) NOT NULL DEFAULT 'belum_terlaksana',
  tahun_ajaran VARCHAR(20),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX(komponen), INDEX(status)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(PDOException $e){ error_log($e->getMessage()); }

$status_opts=['belum_terlaksana'=>'Belum Terlaksana','proses'=>'Proses','terlaksana'=>'Terlaksana'];
$status_badge=['belum_terlaksana'=>'badge-secondary','proses'=>'badge-warning','terlaksana'=>'badge-success'];
$status_icon=['belum_terlaksana'=>'fa-clock','proses'=>'fa-sync fa-spin','terlaksana'=>'fa-check-circle'];

$upload_dir = __DIR__ . '/../assets/dokumen/program_kerja/';
if(!is_dir($upload_dir)) @mkdir($upload_dir,0755,true);

$message='';
if(isset($_SESSION['flash_message'])){ $message=$_SESSION['flash_message']; unset($_SESSION['flash_message']); }

$is_editable = in_array($user_level, ['admin','kepala_madrasah']);
$redirect=$_SERVER['PHP_SELF'].(!empty($_GET['session_type'])?'?session_type='.urlencode($_GET['session_type']):'');

// Keterkaitan RKJM: hitung di luar blok POST agar tersedia di GET.
$rkjm_docs = prokerRkjmDocuments($pdo);
$rkjm_doc_id=(int)($_GET['rkjm_doc']??0);
if($rkjm_doc_id<=0) $rkjm_doc_id=function_exists('prokerRkjmBestDocumentId')?prokerRkjmBestDocumentId($pdo,$tahun_ajaran):prokerRkjmDefaultDocumentId($pdo,$tahun_ajaran);
$rkjm_coverage=prokerRkjmCoverage($pdo,$rkjm_doc_id,$tahun_ajaran);
$rkjm_bad=prokerRkjmValidasiSemua($pdo);
$tahun_awal_ta=(int)substr($tahun_ajaran,0,4);
$rkjm_prog_list=[];
foreach($rkjm_docs as $rdc){
 $rkjm_prog_list[(int)$rdc['id']]=[
  'id'=>(int)$rdc['id'],
  'periode'=>(int)$rdc['tahun_awal'].'-'.(int)$rdc['tahun_akhir'],
  'nomor'=>(string)($rdc['nomor_dokumen']??''),
  'programs'=>prokerRkjmPrograms($pdo,(int)$rdc['id'],$tahun_awal_ta),
 ];
}

if($_SERVER['REQUEST_METHOD']=='POST' && $is_editable){
 if(isset($_POST['add_master_komponen'])){
  $nomor=(int)($_POST['nomor']??0);
  $nama=trim($_POST['nama']??'');
  $ruang=trim($_POST['ruang']??'');
  if($nomor<1||$nama===''){
   $_SESSION['flash_message']=['type'=>'danger','text'=>'Nomor dan Nama Komponen wajib diisi!'];
  } else {
   try {
    $cekNo=$pdo->prepare("SELECT COUNT(*) FROM tb_program_kerja_master_komponen WHERE nomor=?"); $cekNo->execute([$nomor]);
    if($cekNo->fetchColumn()>0){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Nomor komponen sudah ada!']; }
    else {
     $stmt=$pdo->prepare("INSERT INTO tb_program_kerja_master_komponen (nomor,nama,ruang,status) VALUES (?,?,?,'Aktif')");
     $ok=$stmt->execute([$nomor,$nama,$ruang]);
     if($ok){ $_SESSION['flash_message']=['type'=>'success','text'=>'Komponen baru berhasil ditambahkan!']; logActivity($pdo,$_SESSION['username']??'system','Tambah Master Komponen Program Kerja',"No $nomor - $nama"); }
     else { $_SESSION['flash_message']=['type'=>'danger','text'=>'Gagal menambahkan komponen!']; }
    }
   } catch(Throwable $e){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Error: '.$e->getMessage()]; }
  }
  header("Location: $redirect"); exit;
 }
 elseif(isset($_POST['update_master_komponen'])){
  $nomor=(int)($_POST['nomor']??0);
  $nama=trim($_POST['nama']??'');
  $ruang=trim($_POST['ruang']??'');
  if($nomor<1||$nama===''){
   $_SESSION['flash_message']=['type'=>'danger','text'=>'Nomor dan Nama Komponen wajib diisi!'];
  } else {
   try {
    $cekNo=$pdo->prepare("SELECT COUNT(*) FROM tb_program_kerja_master_komponen WHERE nomor=?"); $cekNo->execute([$nomor]);
    if($cekNo->fetchColumn()==0){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Komponen dengan nomor tsb tidak ditemukan!']; }
    else {
     $stmt=$pdo->prepare("UPDATE tb_program_kerja_master_komponen SET nama=?,ruang=? WHERE nomor=?");
     $ok=$stmt->execute([$nama,$ruang,$nomor]);
     if($ok){ $_SESSION['flash_message']=['type'=>'success','text'=>'Komponen no '.$nomor.' berhasil diupdate!']; logActivity($pdo,$_SESSION['username']??'system','Update Master Komponen Program Kerja',"No $nomor - $nama"); }
     else { $_SESSION['flash_message']=['type'=>'danger','text'=>'Gagal update komponen!']; }
    }
   } catch(Throwable $e){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Error: '.$e->getMessage()]; }
  }
  header("Location: $redirect"); exit;
 }
 elseif(isset($_POST['delete_master_komponen'])){
  $nomor=(int)($_POST['nomor']??0);
  if($nomor<1){
   $_SESSION['flash_message']=['type'=>'danger','text'=>'Nomor komponen tidak valid!'];
  } else {
   try {
    $buktiRows=$pdo->prepare("SELECT bukti FROM tb_program_kerja WHERE komponen=? AND bukti IS NOT NULL AND bukti<>''");
    $buktiRows->execute([$nomor]);
    foreach($buktiRows->fetchAll(PDO::FETCH_COLUMN,0) as $bf){ if($bf && file_exists($upload_dir.$bf)) @unlink($upload_dir.$bf); }
    $pdo->prepare("DELETE FROM tb_program_kerja WHERE komponen=?")->execute([$nomor]);
    $pdo->prepare("DELETE FROM tb_program_kerja_master_detail WHERE komponen=?")->execute([$nomor]);
    $delM=$pdo->prepare("DELETE FROM tb_program_kerja_master_komponen WHERE nomor=?");
    $ok=$delM->execute([$nomor]);
    if($ok){ $_SESSION['flash_message']=['type'=>'success','text'=>'Master komponen no '.$nomor.' berhasil dihapus!']; logActivity($pdo,$_SESSION['username']??'system','Hapus Master Komponen Program Kerja',"No $nomor"); }
    else { $_SESSION['flash_message']=['type'=>'danger','text'=>'Gagal menghapus master komponen!']; }
   } catch(Throwable $e){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Error: '.$e->getMessage()]; }
  }
  header("Location: $redirect"); exit;
 }
  elseif(isset($_POST['add_master_detail'])){
   $program=trim($_POST['program']??''); $kegiatan=trim($_POST['kegiatan']??'');
   $ruang=trim($_POST['ruang']??'');
   $rkjmDocId=(int)($_POST['rkjm_document_id']??0);
   $rkjmProgramId=(int)($_POST['rkjm_program_id']??0);
   $link=prokerRkjmValidateLink($pdo,$rkjmDocId,$rkjmProgramId);
   $komponen=0; $err='';
   if(($_POST['komponen']??'')==='new'){
    $nomor=(int)($_POST['new_nomor']??0); $nama=trim($_POST['new_nama']??'');
    if($nomor<1||$nama===''){ $err='Nomor dan Nama Komponen baru wajib diisi!'; }
    else {
     try {
      $cekNo=$pdo->prepare("SELECT COUNT(*) FROM tb_program_kerja_master_komponen WHERE nomor=?"); $cekNo->execute([$nomor]);
      if($cekNo->fetchColumn()>0){ $err='Nomor komponen sudah ada!'; }
      else {
       $pdo->prepare("INSERT INTO tb_program_kerja_master_komponen (nomor,nama,ruang,status) VALUES (?,?,?,'Aktif')")->execute([$nomor,$nama,$ruang]);
       $komponen=$nomor;
      }
     } catch(Throwable $e){ $err='Error: '.$e->getMessage(); }
    }
   } else {
    $komponen=(int)($_POST['komponen']??0);
    if($komponen>0 && $ruang!==''){
     try { $pdo->prepare("UPDATE tb_program_kerja_master_komponen SET ruang=? WHERE nomor=?")->execute([$ruang,$komponen]); } catch(Throwable $e){}
    }
   }
   if($err!==''){ $_SESSION['flash_message']=['type'=>'danger','text'=>$err]; }
   elseif(!$link['ok']){ $_SESSION['flash_message']=['type'=>'danger','text'=>$link['message']]; }
   elseif($komponen<1||$program===''||$kegiatan===''){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Komponen, Program dan Kegiatan wajib diisi!']; }
   else {
    try {
     if($rkjmProgramId>0){
      $cekDup=$pdo->prepare("SELECT COUNT(*) FROM tb_program_kerja_master_detail WHERE rkjm_program_id=?");
      $cekDup->execute([$rkjmProgramId]);
      if((int)$cekDup->fetchColumn()>0){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Program RKJM tersebut sudah dipetakan ke komponen.']; header("Location: $redirect"); exit; }
     }
     $mx=$pdo->prepare("SELECT COALESCE(MAX(urutan),0)+1 FROM tb_program_kerja_master_detail WHERE komponen=?"); $mx->execute([$komponen]); $u=(int)$mx->fetchColumn();
     $rkjmKode=$link['program']?trim((string)($link['program']['kode_program']??'')):'';
     $stmt=$pdo->prepare("INSERT INTO tb_program_kerja_master_detail (komponen,program,kegiatan,tujuan,indikator,target,penanggung_jawab,anggaran,sumber_dana,evaluasi,tindak_lanjut,urutan,rkjm_document_id,rkjm_program_id,rkjm_kode) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
     $ang=(float)preg_replace('/[^0-9]/','',$_POST['anggaran']??'0');
     $ok=$stmt->execute([$komponen,$program,$kegiatan,trim($_POST['tujuan']??''),trim($_POST['indikator']??''),trim($_POST['target']??''),trim($_POST['penanggung_jawab']??''),$ang,trim($_POST['sumber_dana']??''),trim($_POST['evaluasi']??''),trim($_POST['tindak_lanjut']??''),$u,($rkjmProgramId>0?$rkjmDocId:null),($rkjmProgramId>0?$rkjmProgramId:null),($rkjmKode!==''?$rkjmKode:null)]);
     if($ok){ $_SESSION['flash_message']=['type'=>'success','text'=>'Program kerja berhasil disimpan!']; logActivity($pdo,$_SESSION['username']??'system','Tambah Detail Program Kerja',"Komp $komponen - $program"); }
     else { $_SESSION['flash_message']=['type'=>'danger','text'=>'Gagal menambah detail!']; }
    } catch(Throwable $e){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Error: '.$e->getMessage()]; }
   }
   header("Location: $redirect"); exit;
  }
  elseif(isset($_POST['update_master_detail'])){
   $id=(int)($_POST['id']??0); $komponen=(int)($_POST['komponen']??0); $program=trim($_POST['program']??''); $kegiatan=trim($_POST['kegiatan']??'');
   $rkjmDocId=(int)($_POST['rkjm_document_id']??0);
   $rkjmProgramId=(int)($_POST['rkjm_program_id']??0);
   $link=prokerRkjmValidateLink($pdo,$rkjmDocId,$rkjmProgramId);
   if($id<=0||$komponen<1||$program===''||$kegiatan===''){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Data tidak valid!']; }
   elseif(!$link['ok']){ $_SESSION['flash_message']=['type'=>'danger','text'=>$link['message']]; }
   else {
    try {
     if($rkjmProgramId>0){
      $cekDup=$pdo->prepare("SELECT COUNT(*) FROM tb_program_kerja_master_detail WHERE rkjm_program_id=? AND id<>?");
      $cekDup->execute([$rkjmProgramId,$id]);
      if((int)$cekDup->fetchColumn()>0){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Program RKJM tersebut sudah dipetakan ke komponen lain.']; header("Location: $redirect"); exit; }
     }
     $rkjmKode=$link['program']?trim((string)($link['program']['kode_program']??'')):'';
     $ang=(float)preg_replace('/[^0-9]/','',$_POST['anggaran']??'0');
     $stmt=$pdo->prepare("UPDATE tb_program_kerja_master_detail SET komponen=?,program=?,kegiatan=?,tujuan=?,indikator=?,target=?,penanggung_jawab=?,anggaran=?,sumber_dana=?,evaluasi=?,tindak_lanjut=?,rkjm_document_id=?,rkjm_program_id=?,rkjm_kode=? WHERE id=?");
     $ok=$stmt->execute([$komponen,$program,$kegiatan,trim($_POST['tujuan']??''),trim($_POST['indikator']??''),trim($_POST['target']??''),trim($_POST['penanggung_jawab']??''),$ang,trim($_POST['sumber_dana']??''),trim($_POST['evaluasi']??''),trim($_POST['tindak_lanjut']??''),($rkjmProgramId>0?$rkjmDocId:null),($rkjmProgramId>0?$rkjmProgramId:null),($rkjmKode!==''?$rkjmKode:null),$id]);
     if($ok){ $_SESSION['flash_message']=['type'=>'success','text'=>'Detail program diupdate!']; logActivity($pdo,$_SESSION['username']??'system','Update Detail Program Kerja',"ID $id"); }
     else { $_SESSION['flash_message']=['type'=>'danger','text'=>'Gagal update!']; }
    } catch(Throwable $e){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Error: '.$e->getMessage()]; }
   }
   header("Location: $redirect"); exit;
  }
  elseif(isset($_POST['delete_master_detail'])){
   $id=(int)($_POST['id']??0);
   try { $ok=$pdo->prepare("DELETE FROM tb_program_kerja_master_detail WHERE id=?")->execute([$id]); $_SESSION['flash_message']=$ok?['type'=>'success','text'=>'Detail dihapus!']:['type'=>'danger','text'=>'Gagal hapus!']; if($ok) logActivity($pdo,$_SESSION['username']??'system','Hapus Detail Program Kerja',"ID $id"); }
   catch(Throwable $e){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Error: '.$e->getMessage()]; }
   header("Location: $redirect"); exit;
  }
  elseif(isset($_POST['delete_komponen_program'])){
   $komponen=(int)($_POST['komponen']??0);
  if($komponen>=1){
   try {
    $buktiRows=$pdo->prepare("SELECT bukti FROM tb_program_kerja WHERE komponen=? AND bukti IS NOT NULL AND bukti<>''");
    $buktiRows->execute([$komponen]);
    foreach($buktiRows->fetchAll(PDO::FETCH_COLUMN,0) as $bf){ if($bf && file_exists($upload_dir.$bf)) @unlink($upload_dir.$bf); }
    $del=$pdo->prepare("DELETE FROM tb_program_kerja WHERE komponen=?");
    $ok=$del->execute([$komponen]);
    if($ok){ $_SESSION['flash_message']=['type'=>'success','text'=>'Semua program pada komponen '.$komponen.' dihapus!']; logActivity($pdo,$_SESSION['username']??'system','Hapus Program Kerja Per Komponen',"Komponen $komponen"); }
    else { $_SESSION['flash_message']=['type'=>'danger','text'=>'Gagal menghapus!']; }
   } catch(Throwable $e){ $_SESSION['flash_message']=['type'=>'danger','text'=>'Error: '.$e->getMessage()]; }
  } else {
   $_SESSION['flash_message']=['type'=>'danger','text'=>'Komponen tidak valid!'];
  }
  header("Location: $redirect"); exit;
 }
  if(isset($_POST['sync_rkjm'])){
   $syncDocId=(int)($_POST['rkjm_document_id']??0); if($syncDocId<=0) $syncDocId=$rkjm_doc_id;
   $sync=prokerRkjmSync($pdo,$syncDocId,$tahun_ajaran,$komponen_list,['update'=>!empty($_POST['sync_update'])]);
   $_SESSION['rkjm_sync_result']=$sync;
   $msg='Sinkron RKJM: '.$sync['inserted'].' program masuk ke Komponen, '.$sync['updated'].' diperbarui, '.$sync['skipped'].' sudah tertaut.';
   if($sync['failed']) $msg.=' '.count($sync['failed']).' program GAGAL (lihat Diagnostik Sinkron).';
   if(!empty($sync['error'])){ $_SESSION['flash_message']=['type'=>$sync['failed']?'warning':'danger','text'=>$sync['error'].' '.$msg]; }
   else { $_SESSION['flash_message']=['type'=>'success','text'=>$msg]; }
   logActivity($pdo,$_SESSION['username']??'system','Sinkron Komponen dari RKJM',"Doc $syncDocId: +{$sync['inserted']} ~{$sync['updated']} !".count($sync['failed']));
   header("Location: $redirect"); exit;
  }
  elseif(isset($_POST['repair_rkjm'])){
   $n=prokerRkjmRepairLinks($pdo);
   $_SESSION['flash_message']=['type'=>'success','text'=>'Tautan RKJM tidak valid dibersihkan: '.$n.' komponen. Jalankan Sinkron dari RKJM untuk menautkan ulang.']; logActivity($pdo,$_SESSION['username']??'system','Perbaiki Tautan RKJM Komponen',"$n baris");
   header("Location: $redirect"); exit;
  }
}

$rekap_komponen=[];
try {
 $rows=$pdo->query("SELECT komponen,status,COUNT(*) c FROM tb_program_kerja GROUP BY komponen,status")->fetchAll(PDO::FETCH_ASSOC);
 foreach($rows as $r){ $k=(int)$r['komponen']; if(!isset($rekap_komponen[$k])) $rekap_komponen[$k]=['belum_terlaksana'=>0,'proses'=>0,'terlaksana'=>0,'total'=>0]; $s=$r['status']??'belum_terlaksana'; if(!isset($status_opts[$s])) $s='belum_terlaksana'; $rekap_komponen[$k][$s]=(int)$r['c']; $rekap_komponen[$k]['total']+=(int)$r['c']; }
} catch(PDOException $e){}

// ---- Data ringkas Komponen Program Kerja (master detail) + tautan RKJM + PKM tahun ini ----
$detail_rows = [];
try {
 $detail_rows = $pdo->query("SELECT * FROM tb_program_kerja_master_detail ORDER BY komponen ASC, urutan ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e){ $detail_rows = []; }

$rkjm_prog_map = [];
foreach($rkjm_prog_list as $docOpt){
 foreach($docOpt['programs'] as $p){
  $rkjm_prog_map[(int)$p['id']] = [
   'nama'=>(string)$p['nama_program'],
   'kode'=>(string)($p['kode_program']??''),
   'periode'=>(string)($docOpt['periode']??''),
   'bidang'=>(string)($p['bidang_nama']??''),
   'target'=>trim((string)($p['target_tahun']??'')),
  ];
 }
}

$pkm_count = [];
try {
 $stPkm=$pdo->prepare("SELECT rkjm_program_id, COUNT(*) c FROM tb_program_kerja WHERE tahun_ajaran=? AND rkjm_program_id IS NOT NULL AND rkjm_program_id>0 GROUP BY rkjm_program_id");
 $stPkm->execute([$tahun_ajaran]);
 foreach($stPkm->fetchAll(PDO::FETCH_ASSOC) as $r){ $pkm_count[(int)$r['rkjm_program_id']]=(int)$r['c']; }
} catch(Throwable $e){ $pkm_count=[]; }

$filter_komponen = isset($_GET['komponen']) ? (int)$_GET['komponen'] : 0;
$filter_sinkron = trim((string)($_GET['sinkron'] ?? ''));
if(!in_array($filter_sinkron, ['tertaut','belum'], true)) $filter_sinkron='';
$filter_pkm = trim((string)($_GET['pkm'] ?? ''));
if(!in_array($filter_pkm, ['ada','belum'], true)) $filter_pkm='';

$rows_view = [];
$cnt_total = count($detail_rows);
$cnt_linked = 0;
$cnt_pkm = 0;
foreach($detail_rows as $d){
 $linked = !empty($d['rkjm_program_id']);
 $adaPkm = $linked && !empty($pkm_count[(int)$d['rkjm_program_id']]);
 if($linked) $cnt_linked++;
 if($adaPkm) $cnt_pkm++;
 if($filter_komponen>0 && (int)$d['komponen']!==$filter_komponen) continue;
 if($filter_sinkron==='tertaut' && !$linked) continue;
 if($filter_sinkron==='belum' && $linked) continue;
 if($filter_pkm==='ada' && !$adaPkm) continue;
 if($filter_pkm==='belum' && $adaPkm) continue;
 $rows_view[] = $d;
}
$cnt_lepas = $cnt_total - $cnt_linked;

$css_libs=['https://cdn.datatables.net/1.10.25/css/dataTables.bootstrap4.min.css'];
$js_libs=['https://cdn.datatables.net/1.10.25/js/jquery.dataTables.min.js','https://cdn.datatables.net/1.10.25/js/dataTables.bootstrap4.min.js'];
include '../templates/header.php';
include '../templates/sidebar.php';
?>
<style>
.table-responsive td{font-size:.85rem;vertical-align:top}
.table-responsive th{font-size:.8rem;white-space:nowrap}
#modalTambahDetail textarea,#modalEditDetail textarea{min-height:140px;resize:vertical}
.komponen-table td{vertical-align:middle}
.komponen-table .komponen-main-row:hover{background:#f6f8ff}
.komponen-card .card-header{border-bottom:1px solid #eef1f7}
.komponen-detail-wrap{background:#fbfcff;border-left:3px solid #6777ef;padding:10px 14px}
.komponen-detail-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px 16px}
.komponen-detail-label{display:block;font-size:.68rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:#7b839c;margin-bottom:2px}
.komponen-detail-val{font-size:.8rem;color:#333c5e;line-height:1.45}
.btn-komponen-expand{width:28px!important;height:28px!important;min-height:28px!important;padding:0!important;border-radius:8px!important;border:1px solid #dbe1ef!important;background:#fff!important;color:#5a6285!important;box-shadow:none!important;display:inline-flex!important;align-items:center;justify-content:center;line-height:1;vertical-align:middle}
.btn-komponen-expand:hover,.btn-komponen-expand:focus,.btn-komponen-expand:active{background:#eef1ff!important;border-color:#c9d1ff!important;color:#3d4bb3!important;box-shadow:none!important;transform:none!important;outline:none!important}
.btn-komponen-expand.is-open,.btn-komponen-expand.is-open:hover,.btn-komponen-expand.is-open:focus,.btn-komponen-expand.is-open:active{background:#6777ef!important;border-color:#6777ef!important;color:#fff!important}
.btn-komponen-expand i{font-size:12px;line-height:1;color:inherit}
</style>
<div class="main-content">
<section class="section">
<div class="section-header">
<h1>Komponen Program Kerja <small style="font-size:55%;font-weight:700;margin-left:8px;vertical-align:middle;color:#5f6fb4;background:#eef1ff;border:1px solid #d6dcff;border-radius:999px;padding:4px 10px;">TA: <?=htmlspecialchars($tahun_ajaran)?></small></h1>
<div class="section-header-breadcrumb"><div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div><div class="breadcrumb-item">Program Kerja</div><div class="breadcrumb-item">Komponen Program Kerja</div></div>
</div>
<div class="section-body">
<?php
$cov=$rkjm_coverage;
$cov_doc=$cov['document'];
$cov_color=$cov['persen']>=100?'#47c363':($cov['persen']>=60?'#ffa426':'#fc544b');
?>
<div class="card mb-3 border-0 shadow-sm" style="border-radius:14px;">
<div class="card-body p-3">
<?php if(!$rkjm_docs):?>
  <div class="d-flex align-items-start" style="gap:10px;">
    <i class="fas fa-link text-muted mt-1"></i>
    <div>
      <div class="font-weight-bold text-dark">Komponen belum terhubung ke RKJM</div>
      <div class="small text-muted">Belum ada dokumen RKJM. Susun RKJM lebih dulu agar Komponen Program Kerja menjadi penjabaran program RKJM.
      <a href="rkjm.php" class="font-weight-bold">Buka Pengaturan RKJM</a></div>
    </div>
  </div>
<?php else:?>
  <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:10px;">
    <div class="d-flex align-items-center" style="gap:10px;">
      <span class="badge badge-light border font-weight-bold" style="font-size:12px;border-radius:999px;">
        <i class="fas fa-book text-primary mr-1"></i>RKJM <?=htmlspecialchars($cov_doc?($cov_doc['tahun_awal'].'-'.$cov_doc['tahun_akhir']):'-')?>
      </span>
      <span class="small text-muted">Setiap program RKJM dipetakan ke satu baris <strong>Komponen / Program Kerja</strong>. Program Kerja tahunan kemudian ditarik dari komponen ini.</span>
    </div>
    <div class="d-flex flex-wrap align-items-center" style="gap:8px;">
      <a href="program_kerja.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-clipboard-list"></i> Program Kerja</a>
      <a href="rkjm_sinkron_diagnostik.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-stethoscope"></i> Diagnostik Sinkron</a>
      <?php if($is_editable):?>
      <form method="POST" class="d-inline-flex align-items-center" style="gap:6px;" id="proker-sync-form">
        <input type="hidden" name="rkjm_document_id" value="<?=(int)$rkjm_doc_id?>">
        <label class="small text-muted mb-0 d-inline-flex align-items-center" style="gap:4px;">
          <input type="checkbox" name="sync_update" value="1"> perbarui isian kosong
        </label>
        <button type="submit" name="sync_rkjm" value="1" class="btn btn-primary btn-sm"><i class="fas fa-sync-alt"></i> Sinkron dari RKJM</button>
      </form>
      <?php if($rkjm_bad):?>
      <form method="POST" class="d-inline-flex" id="proker-repair-form" data-count="<?=count($rkjm_bad)?>">
        <button type="submit" name="repair_rkjm" value="1" class="btn btn-outline-danger btn-sm"><i class="fas fa-unlink"></i> Perbaiki Tautan</button>
      </form>
      <?php endif;?>
      <?php endif;?>
    </div>
  </div>
  <div class="progress mb-2" style="height:8px;border-radius:999px;background:#eef1f8;">
    <div class="progress-bar" role="progressbar" style="width:<?=(int)$cov['persen']?>%;background:<?=$cov_color?>;" aria-valuenow="<?=(int)$cov['persen']?>" aria-valuemin="0" aria-valuemax="100"></div>
  </div>
  <div class="d-flex flex-wrap align-items-center" style="gap:8px;font-size:12px;">
    <span class="badge" style="background:#eef1ff;color:#3d4bb3;border-radius:999px;padding:6px 12px;">
      <strong><?=(int)$cov['terjabarkan']?>/<?=(int)$cov['total_program']?></strong> program RKJM dipetakan (<?=(int)$cov['persen']?>%)
    </span>
    <?php if($cov['missing']):?>
    <details class="w-100 mt-1">
      <summary class="font-weight-bold text-danger" style="cursor:pointer;"><?=count($cov['missing'])?> program RKJM belum dipetakan ke komponen</summary>
      <ul class="small text-muted mt-2 mb-0" style="max-height:180px;overflow:auto;padding-left:20px;">
        <?php foreach($cov['missing'] as $mp):?>
        <li><?=htmlspecialchars(($mp['kode_program']?$mp['kode_program'].' - ':'').$mp['nama_program'])?> <span class="text-muted">(<?=htmlspecialchars((string)($mp['bidang_nama']??'-'))?>)</span></li>
        <?php endforeach;?>
      </ul>
    </details>
    <?php else:?>
    <span class="small text-success font-weight-bold"><i class="fas fa-check-circle mr-1"></i>Semua program RKJM sudah dipetakan ke komponen.</span>
    <?php endif;?>
  </div>
<?php endif;?>
</div>
</div>
<div class="mb-3 d-flex justify-content-end align-items-center flex-wrap">
<div>
<a href="export_komponen_program_kerja_excel.php" class="btn btn-success btn-sm mr-1"><i class="fas fa-file-excel"></i> Excel</a>
<a href="cetak_komponen_program_kerja.php" target="_blank" rel="noopener" class="btn btn-danger btn-sm mr-1"><i class="fas fa-file-pdf"></i> PDF</a>
<?php if($is_editable):?>
<button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target="#modalTambahDetail">
<i class="fas fa-plus"></i> Tambah Program Kerja
</button>
<?php endif;?>
</div>
</div>
<?php if($komponen_list):?>
<div class="card mb-3 border-0 shadow-sm" style="border-radius:14px;">
<div class="card-body p-3">
<div class="row align-items-end">
<div class="col-12 col-md-4 mb-2 mb-md-0">
<label class="small font-weight-bold text-muted mb-1">Filter Komponen</label>
<select id="filter-komponen" class="form-control form-control-sm simad-filter">
<option value="0">Semua Komponen (<?=count($komponen_list)?>)</option>
<?php foreach($komponen_list as $k=>$v):?>
<option value="<?=$k?>" <?=$filter_komponen===(int)$k?'selected':''?>><?=$k?>. <?=htmlspecialchars($v['nama'])?></option>
<?php endforeach;?>
</select>
</div>
<div class="col-6 col-md-3 mb-2 mb-md-0">
<label class="small font-weight-bold text-muted mb-1">Tautan RKJM</label>
<select id="filter-sinkron" class="form-control form-control-sm simad-filter">
<option value="">Semua</option>
<option value="tertaut" <?=$filter_sinkron==='tertaut'?'selected':''?>>Tertaut RKJM</option>
<option value="belum" <?=$filter_sinkron==='belum'?'selected':''?>>Belum tertaut</option>
</select>
</div>
<div class="col-6 col-md-2 mb-2 mb-md-0">
<label class="small font-weight-bold text-muted mb-1">PKM <?=htmlspecialchars($tahun_ajaran)?></label>
<select id="filter-pkm" class="form-control form-control-sm simad-filter">
<option value="">Semua</option>
<option value="ada" <?=$filter_pkm==='ada'?'selected':''?>>Sudah dijabarkan</option>
<option value="belum" <?=$filter_pkm==='belum'?'selected':''?>>Belum dijabarkan</option>
</select>
</div>
<div class="col-12 col-md-3 mb-2 mb-md-0">
<label class="small font-weight-bold text-muted mb-1">Cari</label>
<input type="text" id="search-komponen" class="form-control form-control-sm simad-filter" placeholder="Program, kegiatan, kode RKJM...">
</div>
</div>
<div class="d-flex flex-wrap align-items-center mt-2" style="gap:6px;font-size:12px;">
<span class="badge badge-light border" style="border-radius:999px;padding:5px 11px;">Total <strong><?=$cnt_total?></strong></span>
<span class="badge" style="background:#eef1ff;color:#3d4bb3;border-radius:999px;padding:5px 11px;">Tertaut RKJM <strong><?=$cnt_linked?></strong></span>
<span class="badge" style="background:#fff4e5;color:#a35a00;border-radius:999px;padding:5px 11px;">Belum tertaut <strong><?=$cnt_lepas?></strong></span>
<span class="badge" style="background:#eaf8f2;color:#1f6f5c;border-radius:999px;padding:5px 11px;">Dijabarkan ke PKM <strong><?=$cnt_pkm?></strong></span>
<span class="badge badge-light border ml-auto" style="border-radius:999px;padding:5px 11px;">Tampil <strong id="count-komponen-visible"><?=count($rows_view)?></strong></span>
</div>
</div>
</div>

<div class="d-flex flex-wrap align-items-center justify-content-between mb-2">
<h4 class="mb-0">Komponen &amp; Program Kerja</h4>
<span class="small text-muted">Tombol <strong>+</strong> membuka rincian baris. Tiap komponen punya tabel sendiri; data master ini menjadi sumber PKM tahunan dan RKT.</span>
</div>
<div id="komponen-empty" class="alert alert-light border text-center text-muted py-4 mb-3" style="display:none;">
<i class="fas fa-search-minus mr-1"></i> Tidak ada baris yang cocok dengan pencarian.
</div>
<?php if(!$rows_view):?>
<div class="card"><div class="card-body text-center text-muted py-5">
<em>Belum ada baris komponen pada filter ini.</em>
<?php if($is_editable):?><br><button type="button" class="btn btn-primary btn-sm mt-2" data-toggle="modal" data-target="#modalTambahDetail"><i class="fas fa-plus"></i> Tambah Program Kerja</button><?php endif;?>
</div></div>
<?php else:?>
<?php
$rows_group=[];
foreach($rows_view as $row_r){ $rows_group[(int)$row_r['komponen']][]=$row_r; }
foreach($rows_group as $k=>$group_rows):
 $kom=$komponen_list[$k]??['nama'=>'-','ruang'=>''];
 $g_linked=0; $g_pkm=0;
 foreach($group_rows as $gr){
  if(!empty($gr['rkjm_program_id'])) $g_linked++;
  if(!empty($pkm_count[(int)($gr['rkjm_program_id']??0)])) $g_pkm++;
 }
?>
<div class="card mb-3 komponen-card shadow-sm" style="border-radius:12px;">
<div class="card-header bg-white d-flex flex-wrap align-items-center justify-content-between" style="gap:10px;">
<div class="d-flex align-items-center" style="gap:10px;">
<span class="badge badge-primary" style="font-size:.85rem;border-radius:8px;padding:6px 10px;"><?=$k?></span>
<div>
<div class="font-weight-bold text-dark" style="font-size:.95rem;"><?=htmlspecialchars($kom['nama'])?></div>
<?php if(!empty($kom['ruang'])):?><div class="small text-muted"><?=htmlspecialchars($kom['ruang'])?></div><?php endif;?>
</div>
</div>
<div class="d-flex flex-wrap" style="gap:6px;font-size:12px;">
<span class="badge badge-light border">Program <strong><?=count($group_rows)?></strong></span>
<span class="badge badge-light border">Tertaut RKJM <strong><?=$g_linked?></strong></span>
<span class="badge badge-light border">Dijabarkan PKM <strong><?=$g_pkm?></strong></span>
</div>
</div>
<div class="table-responsive">
<table class="table table-sm table-hover mb-0 komponen-table">
<thead class="thead-light">
<tr>
<th class="text-center" style="width:52px">#</th>
<th style="min-width:240px">Program</th>
<th class="text-center" style="min-width:110px">Kode RKJM</th>
<th class="text-center" style="min-width:140px">Tautan / PKM</th>
<th class="text-center" style="min-width:100px">Aksi</th>
</tr>
</thead>
<tbody>
<?php $no=1; foreach($group_rows as $row):
 $linked=!empty($row['rkjm_program_id']);
 $rk=$linked?($rkjm_prog_map[(int)$row['rkjm_program_id']]??null):null;
 $pkmN=$linked?($pkm_count[(int)$row['rkjm_program_id']]??0):0;
 $search=strtolower(implode(' ', [$k,$kom['nama'],$row['program'],$row['kegiatan'],$row['tujuan']??'',$row['indikator']??'',$row['rkjm_kode']??'',($rk['nama']??'')]));
?>
<tr class="komponen-main-row" data-search="<?=htmlspecialchars($search,ENT_QUOTES,'UTF-8')?>">
<td class="text-center">
<button type="button" class="btn btn-sm btn-komponen-expand" data-target="kom-det-<?=(int)$row['id']?>" title="Tampilkan rincian"><i class="fas fa-plus"></i></button>
<span class="text-muted small"><?=$no++?></span>
</td>
<td>
<?=htmlspecialchars($row['program'])?>
<?php if((float)($row['anggaran']??0)>0):?><br><small class="text-muted">Rp <?=number_format((float)$row['anggaran'],0,',','.')?><?=!empty($row['sumber_dana'])?' &middot; '.htmlspecialchars($row['sumber_dana']):''?></small><?php endif;?>
</td>
<td class="text-center">
<?php if($linked):?><span class="badge badge-info" title="<?=htmlspecialchars($rk['nama']??'Terhubung RKJM',ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars(($row['rkjm_kode']??'')!==''?$row['rkjm_kode']:'RKJM')?></span>
<?php else:?><span class="badge badge-warning">Belum</span><?php endif;?>
</td>
<td class="text-center" style="font-size:11.5px;">
<?php if($linked):?><span class="badge badge-success"><i class="fas fa-link mr-1"></i>Tertaut</span><?php else:?><span class="badge badge-secondary"><i class="fas fa-unlink mr-1"></i>Manual</span><?php endif;?>
<?php if($pkmN>0):?><br><span class="badge badge-light border mt-1" title="Jumlah baris PKM tahun ini">PKM &times;<?=$pkmN?></span><?php else:?><br><span class="badge badge-light border mt-1 text-muted" title="Belum ditarik ke Program Kerja tahun ini">PKM &times;0</span><?php endif;?>
</td>
<td class="text-center" style="white-space:nowrap">
<?php if($is_editable):?>
<button type="button" class="btn btn-sm btn-outline-warning btn-edit-detail"
 data-id="<?=(int)$row['id']?>"
 data-komponen="<?=$k?>"
 data-program="<?=htmlspecialchars($row['program'],ENT_QUOTES,'UTF-8')?>"
 data-kegiatan="<?=htmlspecialchars($row['kegiatan'],ENT_QUOTES,'UTF-8')?>"
 data-tujuan="<?=htmlspecialchars($row['tujuan']??'',ENT_QUOTES,'UTF-8')?>"
 data-indikator="<?=htmlspecialchars($row['indikator']??'',ENT_QUOTES,'UTF-8')?>"
 data-target="<?=htmlspecialchars($row['target']??'',ENT_QUOTES,'UTF-8')?>"
 data-pj="<?=htmlspecialchars($row['penanggung_jawab']??'',ENT_QUOTES,'UTF-8')?>"
 data-anggaran="<?=htmlspecialchars((string)($row['anggaran']??0),ENT_QUOTES,'UTF-8')?>"
 data-sumber="<?=htmlspecialchars($row['sumber_dana']??'',ENT_QUOTES,'UTF-8')?>"
 data-rkjm="<?=(int)($row['rkjm_program_id']??0)?>"
 data-rkjmdoc="<?=(int)($row['rkjm_document_id']??0)?>"
 data-evaluasi="<?=htmlspecialchars($row['evaluasi']??'',ENT_QUOTES,'UTF-8')?>"
 data-tindak="<?=htmlspecialchars($row['tindak_lanjut']??'',ENT_QUOTES,'UTF-8')?>"
 title="Edit"><i class="fas fa-edit"></i></button>
<button type="button" class="btn btn-sm btn-outline-danger btn-del-detail"
 data-id="<?=(int)$row['id']?>"
 data-program="<?=htmlspecialchars($row['program'],ENT_QUOTES,'UTF-8')?>"
 title="Hapus"><i class="fas fa-trash"></i></button>
<?php else:?><span class="text-muted small">-</span><?php endif;?>
</td>
</tr>
<tr class="komponen-detail-row" id="kom-det-<?=(int)$row['id']?>" style="display:none">
<td colspan="5" class="p-0">
<div class="komponen-detail-wrap">
<div class="komponen-detail-grid">
<div class="komponen-detail-item" style="grid-column:1/-1">
<span class="komponen-detail-label">Kegiatan</span>
<div class="komponen-detail-val"><?=nl2br(htmlspecialchars($row['kegiatan']??'-'))?></div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Tujuan</span>
<div class="komponen-detail-val"><?=nl2br(htmlspecialchars($row['tujuan']??'-'))?></div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Indikator Keberhasilan</span>
<div class="komponen-detail-val"><?=nl2br(htmlspecialchars($row['indikator']??'-'))?></div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Target</span>
<div class="komponen-detail-val"><?=htmlspecialchars($row['target']??'-')?></div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Penanggung Jawab</span>
<div class="komponen-detail-val"><?=htmlspecialchars($row['penanggung_jawab']??'-')?></div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Anggaran / Sumber Dana</span>
<div class="komponen-detail-val"><?=(float)($row['anggaran']??0)>0?'Rp '.number_format((float)$row['anggaran'],0,',','.'):'-'?><?=!empty($row['sumber_dana'])?' ('.htmlspecialchars($row['sumber_dana']).')':''?></div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Program RKJM</span>
<div class="komponen-detail-val">
<?php if($linked):?>
<?=htmlspecialchars(($rk['kode']??'')!==''?$rk['kode'].' - ':'')?><?=htmlspecialchars($rk['nama']??($row['rkjm_kode']??'-'))?>
<?php if(!empty($rk['periode'])):?><br><small class="text-muted">RKJM <?=htmlspecialchars($rk['periode'])?><?=!empty($rk['bidang'])?' &middot; '.htmlspecialchars($rk['bidang']):''?></small><?php endif;?>
<?php if(!empty($rk['target'])):?><br><small class="text-muted">Target tahun: <?=htmlspecialchars($rk['target'])?></small><?php endif;?>
<?php else:?><span class="text-muted">Belum ditautkan ke RKJM</span><?php endif;?>
</div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Penjabaran PKM <?=htmlspecialchars($tahun_ajaran)?></span>
<div class="komponen-detail-val">
<?php if($pkmN>0):?><span class="badge badge-success"><?=$pkmN?> baris Program Kerja</span>
<?php else:?><span class="text-muted">Belum ditarik ke Program Kerja tahun ini</span>
<?php if($is_editable):?> <a href="program_kerja.php" class="small font-weight-bold">Tarik di Program Kerja</a><?php endif;?>
<?php endif;?>
</div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Evaluasi</span>
<div class="komponen-detail-val"><?=nl2br(htmlspecialchars($row['evaluasi']??'-'))?></div>
</div>
<div class="komponen-detail-item">
<span class="komponen-detail-label">Tindak Lanjut</span>
<div class="komponen-detail-val"><?=nl2br(htmlspecialchars($row['tindak_lanjut']??'-'))?></div>
</div>
</div>
</div>
</td>
</tr>
<?php endforeach;?>
</tbody>
</table>
</div>
<div class="no-result-row text-center text-muted small py-3" style="display:none;">Tidak ada baris yang cocok dengan pencarian.</div>
</div>
<?php endforeach;?>
<?php endif;?>
<?php else:?>
<div class="alert alert-warning text-center py-4">
<i class="fas fa-folder-open fa-2x mb-2 d-block"></i>
<p class="mb-0">Belum ada komponen program kerja. Tambahkan komponen lebih dulu.</p>
</div>
<?php endif;?>

</div>
</section>
</div>

<?php
$rkjmSelectOptions='<option value="">-- Tidak terhubung RKJM (input manual) --</option>';
foreach($rkjm_prog_list as $docOpt){
 $rkjmSelectOptions.='<optgroup label="RKJM '.htmlspecialchars($docOpt['periode'].($docOpt['nomor']!==''?' | '.$docOpt['nomor']:''),ENT_QUOTES,'UTF-8').'">';
 foreach($docOpt['programs'] as $p){
  $keg=prokerRkjmParseKegiatan($p['kegiatan_utama']??'');
  $target=trim((string)($p['target_tahun']??'')); if($target==='') $target=trim((string)($p['target_akhir']??''));
  $label=((string)($p['kode_program']??'')!==''?(string)$p['kode_program'].' - ':'').$p['nama_program'];
  $rkjmSelectOptions.='<option value="'.(int)$p['id'].'"'
   .' data-doc="'.(int)$docOpt['id'].'"'
   .' data-komponen="'.(int)prokerKomponenUntukBidang($komponen_list,(string)($p['bidang_nama']??'')).'"'
   .' data-program="'.htmlspecialchars($p['nama_program'],ENT_QUOTES,'UTF-8').'"'
   .' data-kegiatan="'.htmlspecialchars(implode("\n",$keg),ENT_QUOTES,'UTF-8').'"'
   .' data-tujuan="'.htmlspecialchars($p['tujuan']??'',ENT_QUOTES,'UTF-8').'"'
   .' data-indikator="'.htmlspecialchars($p['indikator']??'',ENT_QUOTES,'UTF-8').'"'
   .' data-target="'.htmlspecialchars($target,ENT_QUOTES,'UTF-8').'"'
   .' data-pj="'.htmlspecialchars($p['penanggung_jawab']??'',ENT_QUOTES,'UTF-8').'"'
   .' data-anggaran="'.(float)($p['estimasi_anggaran']??0).'"'
   .' data-sumber="'.htmlspecialchars($p['sumber_dana']??'',ENT_QUOTES,'UTF-8').'"'
   .'>'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</option>';
 }
 $rkjmSelectOptions.='</optgroup>';
}
?>
<div class="modal fade" id="modalTambahDetail" tabindex="-1" role="dialog" aria-hidden="true">
<div class="modal-dialog modal-lg" role="document">
<div class="modal-content">
<div class="modal-header">
<h5 class="modal-title">Tambah Komponen / Program Kerja</h5>
<button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
</div>
<form method="POST">
<div class="modal-body">

<div class="form-group">
<label for="add_detail_komponen">Komponen <span class="text-danger">*</span></label>
<select name="komponen" id="add_detail_komponen" class="form-control" required>
<?php foreach($komponen_list as $kk=>$vv):?>
<option value="<?=$kk?>" data-ruang="<?=htmlspecialchars($vv['ruang']??'',ENT_QUOTES,'UTF-8')?>"><?=$kk?>. <?=htmlspecialchars($vv['nama'])?></option>
<?php endforeach;?>
<option value="new" data-ruang="">+ Tambah Komponen Baru...</option>
</select>
</div>

<div id="box_komponen_baru" style="display:none">
<div class="row">
<div class="col-md-3">
<div class="form-group">
<label for="new_nomor">No <span class="text-danger">*</span></label>
<input type="number" min="1" class="form-control" name="new_nomor" id="new_nomor" placeholder="No">
</div>
</div>
<div class="col-md-9">
<div class="form-group">
<label for="new_nama">Nama Komponen <span class="text-danger">*</span></label>
<input type="text" class="form-control" name="new_nama" id="new_nama" placeholder="Nama komponen baru">
</div>
</div>
</div>
</div>

<div class="form-group">
<label for="add_detail_ruang">Ruang Lingkup</label>
<textarea class="form-control" name="ruang" id="add_detail_ruang" rows="3" placeholder="Ruang lingkup komponen"></textarea>
<small class="text-muted">Ruang lingkup komponen terpilih, bisa diubah.</small>
</div>

<div class="alert alert-light border mb-2"><i class="fas fa-link"></i> Keterkaitan RKJM</div>
<div class="form-group">
<label for="add_detail_rkjm">Program RKJM (induk)</label>
<select name="rkjm_program_id" id="add_detail_rkjm" class="form-control komponen-rkjm-pick"><?=$rkjmSelectOptions?></select>
<input type="hidden" name="rkjm_document_id" value="">
<small class="text-muted">Pilih program RKJM agar komponen ini tercatat sebagai penjabaran RKJM. Program, kegiatan, tujuan, indikator, target, PJ, anggaran, sumber dana terisi otomatis.</small>
</div>
<div class="alert alert-light border mb-2"><i class="fas fa-list"></i> Program Kerja</div>
<div class="row">
<div class="col-md-6">
<div class="form-group">
<label for="add_detail_program">Program <span class="text-danger">*</span></label>
<input type="text" class="form-control" name="program" id="add_detail_program" required placeholder="Nama program">
</div>
</div>
<div class="col-md-6">
<div class="form-group">
<label for="add_detail_kegiatan">Kegiatan <span class="text-danger">*</span></label>
<input type="text" class="form-control" name="kegiatan" id="add_detail_kegiatan" required placeholder="Kegiatan">
</div>
</div>
</div>

<div class="form-group">
<label for="add_detail_tujuan">Tujuan</label>
<textarea class="form-control" name="tujuan" id="add_detail_tujuan" rows="4"></textarea>
</div>

<div class="form-group">
<label for="add_detail_indikator">Indikator Keberhasilan</label>
<textarea class="form-control" name="indikator" id="add_detail_indikator" rows="4"></textarea>
</div>

<div class="form-group">
<label for="add_detail_evaluasi">Evaluasi</label>
<textarea class="form-control" name="evaluasi" id="add_detail_evaluasi" rows="4"></textarea>
</div>

<div class="form-group">
<label for="add_detail_tindak_lanjut">Tindak Lanjut</label>
<textarea class="form-control" name="tindak_lanjut" id="add_detail_tindak_lanjut" rows="4"></textarea>
</div>

<div class="row">
<div class="col-md-4">
<div class="form-group">
<label for="add_detail_target">Target</label>
<input type="text" class="form-control" name="target" id="add_detail_target" placeholder="cth: 100%, selesai tepat waktu">
</div>
</div>
<div class="col-md-4">
<div class="form-group">
<label for="add_detail_pj">Penanggung Jawab</label>
<select name="penanggung_jawab" id="add_detail_pj" class="form-control"><option value="">-- Pilih Jabatan --</option><?php foreach(getJabatanList($pdo) as $j):?><option value="<?=htmlspecialchars($j['nama_jabatan'])?>"><?=htmlspecialchars($j['nama_jabatan'])?></option><?php endforeach;?></select>
</div>
</div>
<div class="col-md-2">
<div class="form-group">
<label for="add_detail_anggaran">Anggaran (Rp)</label>
<input type="text" class="form-control uang" name="anggaran" id="add_detail_anggaran" placeholder="0">
</div>
</div>
<div class="col-md-2">
<div class="form-group">
<label for="add_detail_sumber">Sumber Dana</label>
<input type="text" class="form-control" name="sumber_dana" id="add_detail_sumber" placeholder="BOS / BOP / Komite">
</div>
</div>
</div>

</div>
<div class="modal-footer">
<button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
<button type="submit" name="add_master_detail" value="1" class="btn btn-primary">Simpan</button>
</div>
</form>
</div>
</div>
</div>
<div class="modal fade" id="modalEditDetail" tabindex="-1" role="dialog" aria-hidden="true">
<div class="modal-dialog modal-lg" role="document">
<div class="modal-content">
<div class="modal-header">
<h5 class="modal-title">Edit Program Kerja</h5>
<button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
</div>
<form method="POST">
<input type="hidden" name="id" id="edit_detail_id">
<div class="modal-body">

<div class="form-group">
<label for="edit_detail_rkjm">Program RKJM (induk)</label>
<select name="rkjm_program_id" id="edit_detail_rkjm" class="form-control komponen-rkjm-pick"><?=$rkjmSelectOptions?></select>
<input type="hidden" name="rkjm_document_id" id="editModalDetailHiddenDoc" value="">
<small class="text-muted">Pilih program RKJM agar komponen ini tercatat sebagai penjabaran RKJM.</small>
</div>

<div class="form-group">
<label for="edit_detail_komponen">Komponen <span class="text-danger">*</span></label>
<select name="komponen" id="edit_detail_komponen" class="form-control" required>
<?php foreach($komponen_list as $kk=>$vv):?>
<option value="<?=$kk?>"><?=$kk?>. <?=htmlspecialchars($vv['nama'])?></option>
<?php endforeach;?>
</select>
</div>

<div class="row">
<div class="col-md-6">
<div class="form-group">
<label for="edit_detail_program">Program <span class="text-danger">*</span></label>
<input type="text" class="form-control" name="program" id="edit_detail_program" required>
</div>

</div>
<div class="col-md-6">
<div class="form-group">
<label for="edit_detail_kegiatan">Kegiatan <span class="text-danger">*</span></label>
<input type="text" class="form-control" name="kegiatan" id="edit_detail_kegiatan" required>
</div>
</div>
</div>

<div class="row">
<div class="col-md-6">
<div class="form-group">
<label for="edit_detail_tujuan">Tujuan</label>
<textarea class="form-control" name="tujuan" id="edit_detail_tujuan" rows="4"></textarea>
</div>
</div>
<div class="col-md-6">
<div class="form-group">
<label for="edit_detail_indikator">Indikator Keberhasilan</label>
<textarea class="form-control" name="indikator" id="edit_detail_indikator" rows="4"></textarea>
</div>
</div>
</div>

<div class="row">
<div class="col-md-6">
<div class="form-group">
<label for="edit_detail_evaluasi">Evaluasi</label>
<textarea class="form-control" name="evaluasi" id="edit_detail_evaluasi" rows="4"></textarea>
</div>
</div>
<div class="col-md-6">
<div class="form-group">
<label for="edit_detail_tindak">Tindak Lanjut</label>
<textarea class="form-control" name="tindak_lanjut" id="edit_detail_tindak" rows="4"></textarea>
</div>
</div>
</div>

<div class="row">
<div class="col-md-4">
<div class="form-group">
<label for="edit_detail_target">Target</label>
<input type="text" class="form-control" name="target" id="edit_detail_target" placeholder="cth: 100%, selesai tepat waktu">
</div>
</div>
<div class="col-md-4">
<div class="form-group">
<label for="edit_detail_pj">Penanggung Jawab</label>
<select name="penanggung_jawab" id="edit_detail_pj" class="form-control"><option value="">-- Pilih Jabatan --</option><?php foreach(getJabatanList($pdo) as $j):?><option value="<?=htmlspecialchars($j['nama_jabatan'])?>"><?=htmlspecialchars($j['nama_jabatan'])?></option><?php endforeach;?></select>
</div>
</div>
<div class="col-md-2">
<div class="form-group">
<label for="edit_detail_anggaran">Anggaran (Rp)</label>
<input type="text" class="form-control" name="anggaran" id="edit_detail_anggaran" placeholder="0">
</div>
</div>
<div class="col-md-2">
<div class="form-group">
<label for="edit_detail_sumber">Sumber Dana</label>
<input type="text" class="form-control" name="sumber_dana" id="edit_detail_sumber" placeholder="BOS / BOP / Komite">
</div>
</div>
</div>

</div>

<div class="modal-footer">
<button type="button" class="btn btn-secondary" data-dismiss="modal"><i class="fas fa-times"></i> Batal</button>
<button type="submit" name="update_master_detail" value="1" class="btn btn-primary">Update</button>
</div>
</form>
</div>
</div>
</div>
<form id="delDetailForm" method="POST" style="display:none"><input type="hidden" name="id" id="delDetailId"><input type="hidden" name="delete_master_detail" value="1"></form>
<?php include '../templates/footer.php'; ?>
<script>
$(document).ready(function(){
   function fmtRupiah(v){
    var s=(v+'').trim();
    if(/^\d+\.\d{1,2}$/.test(s)) s=s.split('.')[0];
    s=s.replace(/\D/g,'').replace(/^0+(?=\d)/,'');
    return s? s.replace(/\B(?=(\d{3})+(?!\d))/g,".") : '';
   }
   function rkjmApplyDetail(scope){
    var $s=$(scope).find('.komponen-rkjm-pick'); var $opt=$s.find('option:selected');
    var pid=$s.val();
    $(scope).find('input[name="rkjm_document_id"]').val(pid?($opt.data('doc')||''):'');
    if(!pid){ return; }
    var komp=$opt.data('komponen')||'';
    if(komp){ $(scope).find('select[name="komponen"],#edit_detail_komponen').val(String(komp)); }
    if($opt.data('program')) $(scope).find('input[name="program"],#edit_detail_program').val($opt.data('program'));
    if($opt.data('kegiatan')) $(scope).find('input[name="kegiatan"],#edit_detail_kegiatan').val($opt.data('kegiatan'));
    if($opt.data('tujuan')) $(scope).find('textarea[name="tujuan"],#edit_detail_tujuan').val($opt.data('tujuan'));
    if($opt.data('indikator')) $(scope).find('textarea[name="indikator"],#edit_detail_indikator').val($opt.data('indikator'));
    if($opt.data('target')) $(scope).find('input[name="target"],#edit_detail_target').val($opt.data('target'));
    if($opt.data('anggaran')) $(scope).find('input[name="anggaran"],#edit_detail_anggaran').val(fmtRupiah($opt.data('anggaran')));
    if($opt.data('sumber')) $(scope).find('input[name="sumber_dana"],#edit_detail_sumber').val($opt.data('sumber'));
    if($opt.data('pj')) $(scope).find('select[name="penanggung_jawab"],#edit_detail_pj').val($opt.data('pj'));
    if(window.GDSRefresh){ try{ GDSRefresh($(scope).find('select[name="komponen"],#edit_detail_komponen')); GDSRefresh($(scope).find('select[name="penanggung_jawab"],#edit_detail_pj')); }catch(e){} }
    prokerGrowDetail(scope);
   }
   function prokerGrowDetail(scope){ $(scope).find('textarea').each(function(){ this.style.height='auto'; this.style.height=(this.scrollHeight+2)+'px'; }); }
   $(document).on('submit','#proker-sync-form',function(e){
    if($(this).data('confirmed')){ return true; }
    e.preventDefault();
    var f=this;
    Swal.fire({
     icon:'question',
     title:'Sinkron dari RKJM?',
     text:'Program RKJM yang belum dipetakan akan ditarik menjadi Komponen / Program Kerja. Komponen dan isian dari RKJM akan diisi otomatis.',
     showCancelButton:true,
     confirmButtonText:'Ya, Sinkron',
     cancelButtonText:'Batal',
     confirmButtonColor:'#6777ef'
    }).then(function(r){ if(r.isConfirmed){ $(f).data('confirmed',true); f.submit(); } });
    return false;
   });
   $(document).on('submit','#proker-repair-form',function(e){
    if($(this).data('confirmed')){ return true; }
    e.preventDefault();
    var f=this, n=$(this).data('count')||0;
    Swal.fire({
     icon:'warning',
     title:'Perbaiki tautan RKJM?',
     text:n+' tautan komponen yang tidak valid akan dilepas. Jalankan Sinkron dari RKJM untuk menautkan ulang.',
     showCancelButton:true,
     confirmButtonText:'Ya, Perbaiki',
     cancelButtonText:'Batal',
     confirmButtonColor:'#fc544b'
    }).then(function(r){ if(r.isConfirmed){ $(f).data('confirmed',true); f.submit(); } });
    return false;
   });
   $(document).on('change','.komponen-rkjm-pick',function(){ rkjmApplyDetail($(this).closest('.modal')); });
   $(document).on('click','.btn-edit-detail',function(e){ e.stopPropagation(); var b=$(this); $('#edit_detail_id').val(b.data('id')); $('#edit_detail_komponen').val(b.data('komponen')); $('#edit_detail_program').val(b.data('program')); $('#edit_detail_kegiatan').val(b.data('kegiatan')); $('#edit_detail_tujuan').val(b.data('tujuan')); $('#edit_detail_indikator').val(b.data('indikator')); $('#edit_detail_evaluasi').val(b.data('evaluasi')); $('#edit_detail_tindak').val(b.data('tindak')); $('#edit_detail_target').val(b.data('target')||''); $('#edit_detail_anggaran').val(fmtRupiah(b.data('anggaran')||'')); $('#edit_detail_sumber').val(b.data('sumber')||''); $('#edit_detail_pj').val(b.data('pj')||''); if(b.data('rkjm')){ $('#edit_detail_rkjm').val(String(b.data('rkjm'))); $('#editModalDetailHiddenDoc').val(b.data('rkjmdoc')||''); } else { $('#edit_detail_rkjm').val(''); $('#editModalDetailHiddenDoc').val(''); } if(window.GDSRefresh){ try{ GDSRefresh($('#edit_detail_rkjm')); GDSRefresh($('#edit_detail_pj')); }catch(e){} } $('#modalEditDetail').modal('show'); });
   $(document).on('shown.bs.modal','#modalEditDetail',function(){ prokerGrowDetail('#modalEditDetail'); if(window.GDSRefresh){ try{ GDSRefresh($('#edit_detail_rkjm')); }catch(e){} } });
   $(document).on('click','.btn-del-detail',function(e){ e.stopPropagation(); var id=$(this).data('id'), prog=$(this).data('program'); Swal.fire({title:'Hapus data?',text:'Hapus "'+prog+'"?',icon:'warning',showCancelButton:true,confirmButtonColor:'#d33',confirmButtonText:'Ya, Hapus'}).then(function(res){ if(res.isConfirmed){ $('#delDetailId').val(id); $('#delDetailForm').submit(); }}); });
   // ---- Tabel ringkas: rincian di tombol +, filter & pencarian ----
   $(document).on('click','.btn-komponen-expand',function(){
    var $b=$(this), $row=$('#'+$b.data('target')), open=$row.is(':visible');
    $row.toggle(!open);
    $b.toggleClass('is-open',!open);
    $b.find('i').toggleClass('fa-plus',open).toggleClass('fa-minus',!open);
   });
   function filterKomponenRows(){
    var q=($('#search-komponen').val()||'').toLowerCase().trim();
    var n=0;
    $('.komponen-card').each(function(){
     var $card=$(this), shown=0;
     $card.find('.komponen-main-row').each(function(){
      var ok=!q||($(this).data('search')||'').indexOf(q)!==-1;
      $(this).toggle(ok);
      if(ok){ shown++; } else { $('#'+$(this).find('.btn-komponen-expand').data('target')).hide(); }
     });
     $card.find('.no-result-row').toggle(shown===0);
     $card.toggle(shown>0);
     n+=shown;
    });
    $('#count-komponen-visible').text(n);
    $('#komponen-empty').toggle(n===0);
   }
   $('#search-komponen').on('input', filterKomponenRows);
   function komponenFilterUrl(){
    var p=new URLSearchParams(window.location.search);
    var kv={komponen:$('#filter-komponen').val()||'0',sinkron:$('#filter-sinkron').val()||'',pkm:$('#filter-pkm').val()||''};
    Object.keys(kv).forEach(function(k){ if(kv[k]&&kv[k]!=='0'){ p.set(k,kv[k]); } else { p.delete(k); } });
    var s=p.toString();
    return window.location.pathname+(s?'?'+s:'');
   }
   $('#filter-komponen,#filter-sinkron,#filter-pkm').on('change', function(){ window.location.href=komponenFilterUrl(); });
   function syncKomponenFields(){
     var $s=$('#add_detail_komponen'), isNew=$s.val()==='new';
     $('#box_komponen_baru').toggle(isNew);
     $('#new_nomor,#new_nama').prop('required', isNew);
     $('#add_detail_ruang').val(isNew ? '' : ($s.find('option:selected').data('ruang')||''));
   }
   $('#add_detail_komponen').on('change', syncKomponenFields);
   syncKomponenFields();
   function autoGrow(el){ el.style.height='auto'; el.style.height=(el.scrollHeight+2)+'px'; }
   $(document).on('input','#modalTambahDetail textarea,#modalEditDetail textarea',function(){ autoGrow(this); });
   $('#modalTambahDetail').on('shown.bs.modal',function(){ $(this).find('textarea').each(function(){ autoGrow(this); }); });
   $('#modalEditDetail').on('shown.bs.modal',function(){ $(this).find('textarea').each(function(){ autoGrow(this); }); });
   <?php if($message):?>
   Swal.fire({icon:'<?= $message['type']=='success'?'success':'error'?>',title:'<?= addslashes($message['text'])?>', timer:2000, showConfirmButton:false});
   <?php endif;?>
});
</script>
