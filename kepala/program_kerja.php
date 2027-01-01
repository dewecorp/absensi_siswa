<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/program_kerja_master.php';
require_once '../config/program_kerja_rkjm.php';
require_once '../config/proker_dokumen.php';
require_once '../config/status_otomatis.php';

if (session_status() == PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin','kepala_madrasah'])) redirect('../login.php');

$user_level = getUserLevel();
$is_editable = in_array($user_level, ['admin','kepala_madrasah']);
$page_title = 'Program Kerja Kepala';

$school_profile = getSchoolProfile($pdo);
$tahun_ajaran = $school_profile['tahun_ajaran'] ?? date('Y').'/'.(date('Y')+1);
ensureTbJabatanMaster($pdo);


prokerEnsureMaster($pdo);
$komponen_list=prokerGetKomponenList($pdo);
$matriks=prokerGetMatriks($pdo);
$status_opts=['belum_terlaksana'=>'Belum Terlaksana','proses'=>'Proses','terlaksana'=>'Terlaksana'];
$status_badge=['belum_terlaksana'=>'badge-secondary','proses'=>'badge-warning','terlaksana'=>'badge-success'];
$status_icon=['belum_terlaksana'=>'fa-clock','proses'=>'fa-sync fa-spin','terlaksana'=>'fa-check-circle'];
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
 $cols=$pdo->query("SHOW COLUMNS FROM tb_program_kerja")->fetchAll(PDO::FETCH_COLUMN,0);
 if(!in_array('tahun_ajaran',$cols)) $pdo->exec("ALTER TABLE tb_program_kerja ADD COLUMN tahun_ajaran VARCHAR(20) NULL AFTER tindak_lanjut");
 if(!in_array('bukti',$cols)) $pdo->exec("ALTER TABLE tb_program_kerja ADD COLUMN bukti VARCHAR(255) NULL");
 if(!in_array('waktu_mulai',$cols)) $pdo->exec("ALTER TABLE tb_program_kerja ADD COLUMN waktu_mulai DATE NULL AFTER target");
 if(!in_array('waktu_selesai',$cols)) $pdo->exec("ALTER TABLE tb_program_kerja ADD COLUMN waktu_selesai DATE NULL AFTER waktu_mulai");
 if(!in_array('status',$cols)) $pdo->exec("ALTER TABLE tb_program_kerja ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'belum_terlaksana' AFTER tindak_lanjut");
 if(in_array('waktu',$cols) && in_array('waktu_mulai',$cols)){
  $pdo->exec("UPDATE tb_program_kerja SET waktu_mulai=waktu WHERE (waktu_mulai IS NULL OR waktu_mulai='0000-00-00') AND waktu IS NOT NULL AND waktu REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}'");
 }
 $pdo->exec("UPDATE tb_program_kerja SET status='belum_terlaksana' WHERE status IS NULL OR status=''");
} catch(PDOException $e){ error_log($e->getMessage()); }
prokerRkjmEnsureSchema($pdo);

$upload_dir = __DIR__ . '/../assets/dokumen/program_kerja/';
if(!is_dir($upload_dir)) @mkdir($upload_dir,0755,true);

$message='';
if(isset($_SESSION['flash_message'])){ $message=$_SESSION['flash_message']; unset($_SESSION['flash_message']); }

// Simpan pengaturan dokumen PKM (dipakai cetak_program_kerja.php).
if(isset($_POST['save_pkm_doc']) && $is_editable){
    $redirect=$_SERVER['PHP_SELF'];
    pkmEnsureSchema($pdo);
    if(function_exists('sanitizeRichText')){
        $kp=sanitizeRichText((string)($_POST['kp_kata_pengantar']??''));
        $lb=sanitizeRichText((string)($_POST['kp_latar_belakang']??''));
        $ds=sanitizeRichText((string)($_POST['kp_dasar_penyusunan']??''));
    } else {
        $kp=(string)($_POST['kp_kata_pengantar']??'');
        $lb=(string)($_POST['kp_latar_belakang']??'');
        $ds=(string)($_POST['kp_dasar_penyusunan']??'');
    }
    $tgl=trim((string)($_POST['kp_tanggal']??''));
    $nkp=trim((string)($school_profile['nama_kepala']??($school_profile['kepala_madrasah']??'')));
    $ok=pkmUpsertDocument($pdo,[
        'tahun_ajaran'=>$tahun_ajaran,
        'rkjm_document_id'=>(int)($_POST['kp_rkjm_document_id']??0),
        'nomor_dokumen'=>trim((string)($_POST['kp_nomor']??'')),
        'kecamatan'=>trim((string)($_POST['kp_kecamatan']??'')),
        'nama_pengawas'=>trim((string)($_POST['kp_pengawas']??'')),
        'dasar_penyusunan'=>$ds,
        'kata_pengantar'=>$kp,
        'latar_belakang'=>$lb,
        'tanggal_penyusunan'=>$tgl!==''?$tgl:null,
        'nama_kepala'=>$nkp,
        'status'=>'draf',
        'catatan'=>'',
    ]);
    $_SESSION['flash_message']=$ok?['type'=>'success','text'=>'Pengaturan dokumen Program Kerja disimpan!']:['type'=>'danger','text'=>'Gagal menyimpan pengaturan!'];
    logActivity($pdo,$_SESSION['username']??'system','Simpan Pengaturan Dokumen PKM',"TA $tahun_ajaran");
    header("Location: $redirect"); exit;
}

if($_SERVER['REQUEST_METHOD']=='POST' && $is_editable){
 $redirect=$_SERVER['PHP_SELF'].(!empty($_GET['session_type'])?'?session_type='.urlencode($_GET['session_type']):'');
 if(isset($_POST['add_program'])){
  $komponen=(int)($_POST['komponen']??0);
  $program=trim($_POST['program']??'');
  $kegiatan=trim($_POST['kegiatan']??'');
  $rkjmDocId=(int)($_POST['rkjm_document_id']??0);
  $rkjmProgramId=(int)($_POST['rkjm_program_id']??0);
  // Tautan otomatis diwariskan dari komponen saat program diambil dari komponen.
  if($rkjmProgramId<=0){
   foreach(($matriks[$komponen]??[]) as $_mr){
    if(trim((string)$_mr['program'])===$program && !empty($_mr['rkjm_program_id'])){
     $rkjmProgramId=(int)$_mr['rkjm_program_id']; $rkjmDocId=(int)$_mr['rkjm_document_id'];
     break;
    }
   }
  }
  $link=prokerRkjmValidateLink($pdo,$rkjmDocId,$rkjmProgramId,$tahun_ajaran);
  if(!isset($komponen_list[$komponen])||$program==''||$kegiatan==''){
   $_SESSION['flash_message']=['type'=>'danger','text'=>'Komponen, Program dan Kegiatan wajib diisi!'];
  } elseif(!$link['ok']){
   $_SESSION['flash_message']=['type'=>'danger','text'=>$link['message']];
  } else {
   $anggaran=(float)preg_replace('/[^0-9]/','',$_POST['anggaran']??'0');
   $wm=!empty($_POST['waktu_mulai'])?$_POST['waktu_mulai']:null; $ws=!empty($_POST['waktu_selesai'])?$_POST['waktu_selesai']:null;
   $st=statusAutoDariJadwal($wm,$ws,'proker');
   $rkjmKode=$link['program']?trim((string)($link['program']['kode_program']??'')):'';
   if($rkjmProgramId>0 && $rkjmDocId>0){
    $cekDup=$pdo->prepare("SELECT COUNT(*) FROM tb_program_kerja WHERE tahun_ajaran=? AND rkjm_program_id=?");
    $cekDup->execute([$tahun_ajaran,$rkjmProgramId]);
    if((int)$cekDup->fetchColumn()>0){
     $_SESSION['flash_message']=['type'=>'danger','text'=>'Program RKJM tersebut sudah terjabarkan pada Program Kerja tahun ajaran ini.'];
     header("Location: $redirect"); exit;
    }
   }
    $stmt=$pdo->prepare("INSERT INTO tb_program_kerja (komponen,program,kegiatan,tujuan,indikator,target,waktu_mulai,waktu_selesai,penanggung_jawab,anggaran,sumber_dana,bukti,evaluasi,tindak_lanjut,status,tahun_ajaran,rkjm_document_id,rkjm_program_id,rkjm_kode) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
   $ok=$stmt->execute([$komponen,$program,$kegiatan,trim($_POST['tujuan']??''),trim($_POST['indikator']??''),trim($_POST['target']??''),$wm,$ws,trim($_POST['penanggung_jawab']??''),$anggaran,trim($_POST['sumber_dana']??''),null,'','',$st,$tahun_ajaran,($rkjmProgramId>0?$rkjmDocId:null),($rkjmProgramId>0?$rkjmProgramId:null),($rkjmKode!==''?$rkjmKode:null)]);
   $_SESSION['flash_message']=$ok?['type'=>'success','text'=>'Program kerja ditambahkan!']:['type'=>'danger','text'=>'Gagal menambah!'];
   if($ok) logActivity($pdo,$_SESSION['username']??'system','Tambah Program Kerja',"$program - komp $komponen");
  }
  header("Location: $redirect"); exit;
  } elseif(isset($_POST['update_program'])){
   $id=(int)($_POST['id']??0);
   $komponen=(int)($_POST['komponen']??0);
   $program=trim($_POST['program']??'');
   $kegiatan=trim($_POST['kegiatan']??'');
   $rkjmDocId=(int)($_POST['rkjm_document_id']??0);
   $rkjmProgramId=(int)($_POST['rkjm_program_id']??0);
   // Waris tautan otomatis dari komponen bila tidak diubah manual.
   if($rkjmProgramId<=0){
    foreach(($matriks[$komponen]??[]) as $_mr){
     if(trim((string)$_mr['program'])===$program && !empty($_mr['rkjm_program_id'])){
      $rkjmProgramId=(int)$_mr['rkjm_program_id']; $rkjmDocId=(int)$_mr['rkjm_document_id'];
      break;
     }
    }
   }
   $link=prokerRkjmValidateLink($pdo,$rkjmDocId,$rkjmProgramId,$tahun_ajaran);
   if($id<=0||!isset($komponen_list[$komponen])||$program==''||$kegiatan==''){
    $_SESSION['flash_message']=['type'=>'danger','text'=>'Data tidak valid!'];
   } elseif(!$link['ok']){
    $_SESSION['flash_message']=['type'=>'danger','text'=>$link['message']];
   } else {
    $anggaran=(float)preg_replace('/[^0-9]/','',$_POST['anggaran']??'0');
    $wm=!empty($_POST['waktu_mulai'])?$_POST['waktu_mulai']:null; $ws=!empty($_POST['waktu_selesai'])?$_POST['waktu_selesai']:null;
    $cur=$pdo->prepare("SELECT bukti,status,evaluasi,tindak_lanjut FROM tb_program_kerja WHERE id=?"); $cur->execute([$id]); $curRow=$cur->fetch(PDO::FETCH_ASSOC)?:[];
    $old=$curRow['bukti']??null; $bukti=$old;
    $st=$curRow['status']??'belum_terlaksana'; if(!isset($status_opts[$st])) $st='belum_terlaksana';
    // Status proyeksi dari tanggal yang baru diisi (dipakai untuk gerbang evaluasi).
    $stBaru=statusAutoDariJadwal($wm,$ws,'proker');
    $st=$stBaru;
    if($stBaru==='terlaksana'){
     $ev=trim($_POST['evaluasi']??''); $tl=trim($_POST['tindak_lanjut']??'');
    } else {
     $ev=(string)($curRow['evaluasi']??''); $tl=(string)($curRow['tindak_lanjut']??'');
    }
    $rkjmKode=$link['program']?trim((string)($link['program']['kode_program']??'')):'';
     $stmt=$pdo->prepare("UPDATE tb_program_kerja SET komponen=?,program=?,kegiatan=?,tujuan=?,indikator=?,target=?,waktu_mulai=?,waktu_selesai=?,penanggung_jawab=?,anggaran=?,sumber_dana=?,bukti=?,evaluasi=?,tindak_lanjut=?,status=?,rkjm_document_id=?,rkjm_program_id=?,rkjm_kode=? WHERE id=?");
    $ok=$stmt->execute([$komponen,$program,$kegiatan,trim($_POST['tujuan']??''),trim($_POST['indikator']??''),trim($_POST['target']??''),$wm,$ws,trim($_POST['penanggung_jawab']??''),$anggaran,trim($_POST['sumber_dana']??''),$bukti,$ev,$tl,$st,($rkjmProgramId>0?$rkjmDocId:null),($rkjmProgramId>0?$rkjmProgramId:null),($rkjmKode!==''?$rkjmKode:null),$id]);
   $_SESSION['flash_message']=$ok?['type'=>'success','text'=>'Program kerja diupdate!']:['type'=>'danger','text'=>'Gagal update!'];
   if($ok) logActivity($pdo,$_SESSION['username']??'system','Update Program Kerja',"ID $id");
  }
  header("Location: $redirect"); exit;
  } elseif(isset($_POST['delete_program'])){
  $id=(int)($_POST['id']??0);
  $stmt=$pdo->prepare("DELETE FROM tb_program_kerja WHERE id=?");
   $ok=$stmt->execute([$id]);
  $_SESSION['flash_message']=$ok?['type'=>'success','text'=>'Data dihapus!']:['type'=>'danger','text'=>'Gagal hapus!'];
  if($ok) logActivity($pdo,$_SESSION['username']??'system','Hapus Program Kerja',"ID $id");
  header("Location: $redirect"); exit;
  }
}

// Status mengikuti waktu pelaksanaan (otomatis, bukan manual).
require_once '../config/status_otomatis.php';
statusAutoSyncProker($pdo);

$filter_komponen=isset($_GET['komponen'])?(int)$_GET['komponen']:0;
$filter_status=trim($_GET['status']??''); if(!isset($status_opts[$filter_status])) $filter_status='';
$filter_sinkron=trim($_GET['sinkron']??''); if(!in_array($filter_sinkron,['terhubung','belum'],true)) $filter_sinkron='';
$where=[]; $params=[];
if($filter_komponen>=1){ $where[]="komponen=?"; $params[]=$filter_komponen; }
if($filter_status!==''){ $where[]="status=?"; $params[]=$filter_status; }
if($filter_sinkron==='terhubung'){ $where[]="rkjm_program_id IS NOT NULL AND rkjm_program_id > 0"; }
if($filter_sinkron==='belum'){ $where[]="(rkjm_program_id IS NULL OR rkjm_program_id = 0)"; }
if($where){
 $stmt=$pdo->prepare("SELECT * FROM tb_program_kerja WHERE ".implode(' AND ',$where)." ORDER BY komponen ASC, id ASC");
 $stmt->execute($params); $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
 $rows=$pdo->query("SELECT * FROM tb_program_kerja ORDER BY komponen ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
}
$cnt_st=$pdo->query("SELECT status,COUNT(*) c FROM tb_program_kerja GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);

// ---- Keterkaitan RKJM ----
$tahun_awal_ta=(int)substr($tahun_ajaran,0,4);
$rkjm_docs=prokerRkjmDocuments($pdo);
pkmEnsureSchema($pdo);
$pkm_doc=pkmGetDocument($pdo,$tahun_ajaran);
$rkjm_doc_id=(int)($_GET['rkjm_doc']??0);
if($rkjm_doc_id<=0) $rkjm_doc_id=prokerRkjmDefaultDocumentId($pdo,$tahun_ajaran);
$rkjm_coverage=prokerRkjmCoverage($pdo,$rkjm_doc_id,$tahun_ajaran);
$rkjm_options=[];
foreach($rkjm_docs as $rd){
 $progs=prokerRkjmPrograms($pdo,(int)$rd['id'],$tahun_awal_ta);
 $list=[];
 foreach($progs as $p){
  $keg=prokerRkjmParseKegiatan($p['kegiatan_utama']??'');
  $target=trim((string)($p['target_tahun']??'')); if($target==='') $target=trim((string)($p['target_akhir']??''));
  $list[]=[
   'id'=>(int)$p['id'],
   'kode'=>(string)($p['kode_program']??''),
   'nama'=>(string)$p['nama_program'],
   'bidang'=>(string)($p['bidang_nama']??''),
   'komponen'=>prokerKomponenUntukBidang($komponen_list,(string)($p['bidang_nama']??'')),
   'kegiatan'=>implode("\n",$keg),
   'tujuan'=>(string)($p['tujuan']??''),
   'indikator'=>(string)($p['indikator']??''),
   'target'=>$target,
   'pj'=>(string)($p['penanggung_jawab']??''),
   'anggaran'=>(float)($p['estimasi_anggaran']??0),
   'sumber'=>(string)($p['sumber_dana']??''),
   'status'=>(string)($p['status']??''),
  ];
 }
 $rkjm_options[(int)$rd['id']]=[
  'id'=>(int)$rd['id'],
  'periode'=>(int)$rd['tahun_awal'].'-'.(int)$rd['tahun_akhir'],
  'nomor'=>(string)($rd['nomor_dokumen']??''),
  'programs'=>$list,
 ];
}

$css_libs=[];
$js_libs=['https://cdn.jsdelivr.net/npm/tinymce@6/tinymce.min.js'];
include '../templates/header.php';
include '../templates/sidebar.php';
?>
<style>
.proker-timeline-card{border-radius:12px}
@media (max-width:767.98px){
.proja-toolbar .btn-tambah-wrap{margin-top:.5rem}
.proja-toolbar .btn-tambah-wrap .btn{width:100%}
.proja-card-header{flex-wrap:wrap}
.proja-card-header .card-header-action{width:100%;margin-top:.5rem;justify-content:flex-start!important;flex-wrap:wrap}
.proja-card-header .card-header-action .btn{margin-bottom:.25rem}
}
#addModal textarea,#editModal textarea{min-height:90px;resize:vertical;overflow:hidden}
#table-proker-kepala td{vertical-align:middle;font-size:.82rem}
.kp-detail-wrap{background:#fbfcff;border-left:3px solid #6777ef;padding:10px 14px}
.kp-detail-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px 16px}
.kp-detail-label{display:block;font-size:.68rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:#7b839c;margin-bottom:2px}
.kp-detail-val{font-size:.8rem;color:#333c5e;line-height:1.45}
.btn-kp-expand{width:28px!important;height:28px!important;min-height:28px!important;padding:0!important;border-radius:8px!important;border:1px solid #dbe1ef!important;background:#fff!important;color:#5a6285!important;box-shadow:none!important;display:inline-flex!important;align-items:center!important;justify-content:center!important;line-height:1;vertical-align:middle}
.btn-kp-expand:hover,.btn-kp-expand:focus,.btn-kp-expand:active{background:#eef1ff!important;border-color:#c9d1ff!important;color:#3d4bb3!important;box-shadow:none!important;transform:none!important;outline:none!important}
.btn-kp-expand.is-open,.btn-kp-expand.is-open:hover,.btn-kp-expand.is-open:focus,.btn-kp-expand.is-open:active{background:#6777ef!important;border-color:#6777ef!important;color:#fff!important}
.btn-kp-expand i{font-size:12px;line-height:1;color:inherit}
.kp-eval-wrap{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.kp-eval-box{border-radius:8px;padding:8px 10px;background:#eefaf3;border:1px solid #cdeadd}
.kp-eval-box.kp-eval-tindak{background:#eef1ff;border-color:#d5dbff}
.kp-eval-label{font-size:10.5px;font-weight:800;letter-spacing:.03em;text-transform:uppercase;color:#0f7a53;margin-bottom:3px}
.kp-eval-box.kp-eval-tindak .kp-eval-label{color:#3d4bb3}
.kp-eval-text{font-size:11.5px;color:#334155;line-height:1.5}
@media (max-width:767.98px){.kp-eval-wrap{grid-template-columns:1fr}}
#pkmDocModal .modal-dialog{max-width:860px}
#pkmDocModal .tox-tinymce{border-radius:8px;border-color:#dfe3f0}
</style>
<div class="main-content">
<section class="section">
<div class="section-header">
<h1>Program Kerja Kepala <small style="font-size:55%;font-weight:700;margin-left:8px;vertical-align:middle;color:#5f6fb4;background:#eef1ff;border:1px solid #d6dcff;border-radius:999px;padding:4px 10px;">TA: <?=htmlspecialchars($tahun_ajaran)?></small></h1>
<div class="section-header-breadcrumb"><div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div><div class="breadcrumb-item">Program Kerja</div><div class="breadcrumb-item">Program Kerja Kepala</div></div>
</div>
<div class="section-body">
<div class="row mb-3 align-items-end proja-toolbar">
<div class="col-12 col-md-3 mb-2 mb-md-0">
<label class="font-weight-bold">Filter Komponen</label>
<select id="filter-komponen" class="form-control simad-filter">
<option value="0">Semua Komponen (<?=count($komponen_list)?>)</option>
<?php foreach($komponen_list as $k=>$v):?>
<option value="<?=$k?>" <?=$filter_komponen==$k?'selected':''?>><?=$k?>. <?=htmlspecialchars($v['nama'])?></option>
<?php endforeach;?>
</select>
</div>
<div class="col-12 col-md-3 mb-2 mb-md-0">
<label class="font-weight-bold">Keterkaitan RKJM</label>
<select id="filter-sinkron" class="form-control simad-filter">
<option value="">Semua Program Kerja</option>
<option value="terhubung" <?=$filter_sinkron==='terhubung'?'selected':''?>>Terhubung ke RKJM</option>
<option value="belum" <?=$filter_sinkron==='belum'?'selected':''?>>Belum terhubung RKJM</option>
</select>
</div>
<?php if($is_editable):?>
<div class="col-12 col-md-6 btn-tambah-wrap text-md-right">
<button class="btn btn-primary" data-toggle="modal" data-target="#addModal"><i class="fas fa-plus"></i> Tambah Program</button>
</div>
<?php endif;?>
</div>

<div class="card mb-3 border-0 shadow-sm" style="border-radius:14px;">
<div class="card-body p-3">
<?php if(!$rkjm_docs):?>
  <div class="d-flex align-items-start" style="gap:10px;">
    <i class="fas fa-link text-muted mt-1"></i>
    <div>
      <div class="font-weight-bold text-dark">PKM belum terhubung ke RKJM</div>
      <div class="small text-muted">Belum ada dokumen RKJM. Susun RKJM lebih dulu agar Program Kerja Madrasah menjadi penjabaran program RKJM.
      <a href="rkjm.php" class="font-weight-bold">Buka Pengaturan RKJM</a></div>
    </div>
  </div>
<?php else:
  $cov=$rkjm_coverage;
  $cov_doc=$cov['document'];
  $cov_color=$cov['persen']>=100?'#47c363':($cov['persen']>=60?'#ffa426':'#fc544b');
?>
  <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:10px;">
    <div class="d-flex align-items-center" style="gap:10px;">
      <span class="badge badge-light border font-weight-bold" style="font-size:12px;border-radius:999px;">
        <i class="fas fa-book text-primary mr-1"></i>RKJM <?=htmlspecialchars($cov_doc?($cov_doc['tahun_awal'].'-'.$cov_doc['tahun_akhir']):'-')?>
      </span>
      <span class="small text-muted">Program Kerja ditarik dari <strong>Komponen Program Kerja</strong>. Tautan RKJM dipetakan di halaman Komponen.</span>
    </div>
    <div class="d-flex align-items-center flex-wrap" style="gap:6px;">
      <?php if($rkjm_docs && count($rkjm_docs)>1):?>
      <select id="filter-rkjm-doc" class="form-control form-control-sm simad-filter" style="max-width:210px;">
        <?php foreach($rkjm_docs as $rd):?>
        <option value="<?=(int)$rd['id']?>" <?=$rkjm_doc_id==(int)$rd['id']?'selected':''?>>RKJM <?=(int)$rd['tahun_awal']?>-<?=(int)$rd['tahun_akhir']?></option>
        <?php endforeach;?>
      </select>
      <?php endif;?>
      <a href="komponen_program_kerja.php" class="btn btn-outline-primary btn-sm"><i class="fas fa-layer-group"></i> Kelola Komponen</a>
      <a href="rkjm.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-book-open"></i> RKJM</a>
    </div>
  </div>
  <div class="progress mb-2" style="height:8px;border-radius:999px;background:#eef1f8;">
    <div class="progress-bar" role="progressbar" style="width:<?=(int)$cov['persen']?>%;background:<?=$cov_color?>;" aria-valuenow="<?=(int)$cov['persen']?>" aria-valuemin="0" aria-valuemax="100"></div>
  </div>
  <div class="d-flex flex-wrap align-items-center" style="gap:8px;font-size:12px;">
    <span class="badge" style="background:#eef1ff;color:#3d4bb3;border-radius:999px;padding:6px 12px;">
      <strong><?=(int)$cov['terjabarkan']?>/<?=(int)$cov['total_program']?></strong> program RKJM dipetakan ke komponen (<?=(int)$cov['persen']?>%)
    </span>
    <a href="komponen_program_kerja.php" class="small font-weight-bold text-primary"><i class="fas fa-arrow-right mr-1"></i>Kelola sinkron di Komponen Program Kerja</a>
  </div>
<?php endif;?>
</div>
</div>

<div class="card">
<div class="card-header proja-card-header"><h4>Program Kerja</h4><div class="card-header-action d-flex align-items-center">
<span class="badge badge-info mr-2"><?=count($rows)?> data</span>
<button type="button" class="btn btn-primary btn-sm mr-1" id="btn-toggle-view" data-view="timeline"><i class="fas fa-table mr-1"></i>Tabel Ringkas</button>
<?php $q=http_build_query(array_filter(['komponen'=>$filter_komponen?:null,'status'=>$filter_status?:null])); $qs=$q?'?'.$q:''; ?>
<a href="export_program_kerja_excel.php<?=$qs?>" class="btn btn-success btn-sm mr-1"><i class="fas fa-file-excel"></i> Excel</a>
<?php if($is_editable):?><button type="button" class="btn btn-outline-danger btn-sm mr-1" data-toggle="modal" data-target="#pkmDocModal"><i class="fas fa-cog mr-1"></i>Pengaturan Cetak</button><?php endif;?>
<a href="cetak_program_kerja.php<?=$qs?>" target="_blank" class="btn btn-danger btn-sm"><i class="fas fa-file-pdf"></i> PDF</a>
</div></div>
<div class="card-body">
<style>
.proker-timeline { position: relative; padding: 6px 0 6px 8px; }
.proker-timeline::before { content: ''; position: absolute; left: 57px; top: 10px; bottom: 10px; width: 3px; border-radius: 3px; background: linear-gradient(180deg, #6777ef, #3abaf4); opacity: .35; }
.proker-month { position: relative; z-index: 1; display: inline-block; margin: 14px 0 14px 34px; padding: 4px 16px; border-radius: 20px; background: #6777ef; color: #fff; font-weight: 800; font-size: 12px; letter-spacing: .3px; box-shadow: 0 4px 10px rgba(103,119,239,.35); }
.proker-month:first-child { margin-top: 0; }
.proker-item { position: relative; display: flex; gap: 14px; margin-bottom: 14px; }
.proker-date { flex: 0 0 76px; text-align: center; z-index: 1; }
.proker-date .d { display: block; width: 46px; height: 46px; margin: 0 auto; border-radius: 50%; background: #fff; border: 3px solid var(--tl-color, #6777ef); color: var(--tl-color, #6777ef); font-weight: 800; font-size: 15px; line-height: 40px; box-shadow: 0 3px 8px rgba(0,0,0,.10); }
.proker-date .m { display: block; margin-top: 3px; font-size: 10.5px; font-weight: 800; color: #6c757d; text-transform: uppercase; }
.proker-card { flex: 1; min-width: 0; background: #fff; border: 1px solid #e9edf5; border-radius: 12px; box-shadow: 0 4px 14px rgba(20,30,70,.07); padding: 12px 14px; border-left: 4px solid var(--tl-color, #6777ef); transition: box-shadow .2s ease, transform .2s ease; }
.proker-card:hover { box-shadow: 0 10px 26px rgba(20,30,70,.13); transform: translateY(-2px); }
@media (max-width: 575.98px) {
 .proker-timeline::before { left: 47px; }
 .proker-item { gap: 10px; }
 .proker-date { flex-basis: 60px; }
 .proker-date .d { width: 38px; height: 38px; font-size: 13px; line-height: 32px; }
}
</style>
<?php if(empty($rows)):?>
<div class="text-center text-muted py-5"><i class="far fa-clipboard fa-3x mb-3"></i><br><strong>Belum ada program pada filter ini.</strong></div>
<?php else:?>
<div id="proker-timeline-view">
<?php
$bulan_id=['','Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$cur_kom=''; $pk_palette=['#6777ef','#3abaf4','#47c363','#ffa426','#9467ef','#20c997','#fc544b'];
?>
<div class="proker-timeline">
<?php foreach($rows as $r): $kom=$komponen_list[(int)$r['komponen']]??['nama'=>'-','ruang'=>''];?>
<?php
$kkey=(string)$r['komponen'];
if($kkey!==$cur_kom){ $cur_kom=$kkey; echo '<div class="proker-month"><i class="fas fa-layer-group mr-1"></i>Komponen '.$r['komponen'].'. '.htmlspecialchars($kom['nama']).'</div>'; }
$tl_color=$pk_palette[((int)$r['komponen'])%count($pk_palette)];
$st=(string)($r['status']??'belum_terlaksana'); if(!isset($status_opts[$st])) $st='belum_terlaksana';
$st_badge=$status_badge[$st]??'badge-secondary'; $st_icon=$status_icon[$st]??'fa-clock';
$wm=!empty($r['waktu_mulai'])?formatDateDMY($r['waktu_mulai']):(!empty($r['waktu'])?htmlspecialchars($r['waktu']):'-');
$ws=!empty($r['waktu_selesai'])?formatDateDMY($r['waktu_selesai']):'-';
$dm=!empty($r['waktu_mulai'])?date('d',strtotime($r['waktu_mulai'])):'•';
$mm=!empty($r['waktu_mulai'])?mb_substr($bulan_id[(int)date('n',strtotime($r['waktu_mulai']))],0,3):'';
$keg_cut=mb_strimwidth(strip_tags((string)($r['kegiatan']??'')),0,120,'...');
?>
<div class="proker-item">
<div class="proker-date" style="--tl-color: <?=$tl_color?>;"><span class="d"><?=$dm?></span><span class="m"><?=$mm?></span></div>
<div class="proker-card" style="--tl-color: <?=$tl_color?>;">
<div class="d-flex justify-content-between align-items-center flex-wrap mb-1" style="gap:6px;">
<span class="badge badge-primary px-2 py-1 font-weight-bold" style="font-size:11px;border-radius:6px;"><?=$r['komponen']?>. <?=htmlspecialchars($kom['nama'])?></span>
<span class="badge <?=$st_badge?>"><i class="fas <?=$st_icon?> mr-1"></i><?=htmlspecialchars($status_opts[$st])?></span>
</div>
<h6 class="font-weight-bold text-dark mb-1" style="font-size:14.5px;"><?=htmlspecialchars($r['program'])?></h6>
<?php if(!empty($r['rkjm_program_id'])):?>
<div class="small mb-1" style="font-size:11px;">
<span class="badge" style="background:#eef1ff;color:#3d4bb3;border-radius:999px;">
<i class="fas fa-link mr-1"></i><?=htmlspecialchars($r['rkjm_kode']?:'Terhubung RKJM')?>
</span>
</div>
<?php else:?>
<div class="small mb-1" style="font-size:11px;">
<span class="badge" style="background:#fff4e5;color:#a35a00;border-radius:999px;"><i class="fas fa-unlink mr-1"></i>Belum terhubung RKJM</span>
</div>
<?php endif;?>
<?php if($keg_cut!==''):?><p class="small text-muted mb-2"><?=htmlspecialchars($keg_cut)?></p><?php endif;?>
<div class="small text-muted mb-2" style="font-size:11.5px;line-height:1.8;">
<span class="mr-3"><i class="far fa-calendar-alt mr-1"></i><?=$wm?> s/d <?=$ws?></span>
<?php if(!empty($r['penanggung_jawab'])):?><span class="mr-3"><i class="fas fa-user-tie mr-1"></i><?=htmlspecialchars($r['penanggung_jawab'])?></span><?php endif;?>
<?php if(!empty($r['target'])):?><span class="mr-3"><i class="fas fa-bullseye mr-1"></i>Target: <?=htmlspecialchars($r['target'])?></span><?php endif;?>
<?php if(($r['anggaran']??0)>0):?><span><i class="fas fa-money-bill-wave mr-1"></i>Rp <?=number_format($r['anggaran'],0,',','.')?><?=!empty($r['sumber_dana'])?' ('.htmlspecialchars($r['sumber_dana']).')':''?></span><?php endif;?>
</div>
<?php if(!empty($r['tujuan'])||!empty($r['indikator'])):?>
<div class="small mb-2 p-2 rounded" style="background:#f8fafc;font-size:11.5px;">
<?php if(!empty($r['tujuan'])):?><div><strong class="text-primary">Tujuan:</strong> <?=htmlspecialchars(mb_strimwidth(strip_tags($r['tujuan']),0,100,'...'))?></div><?php endif;?>
<?php if(!empty($r['indikator'])):?><div><strong class="text-success">Indikator:</strong> <?=htmlspecialchars(mb_strimwidth(strip_tags($r['indikator']),0,100,'...'))?></div><?php endif;?>
</div>
<?php endif;?>
<?php if($st==='terlaksana'):?>
<div class="kp-eval-wrap mb-2">
<div class="kp-eval-box">
<div class="kp-eval-label"><i class="fas fa-clipboard-check mr-1"></i>Evaluasi Pelaksanaan</div>
<div class="kp-eval-text"><?=!empty($r['evaluasi'])?nl2br(htmlspecialchars($r['evaluasi'])):'<span class="text-muted font-italic">Belum diisi</span>'?></div>
</div>
<div class="kp-eval-box kp-eval-tindak">
<div class="kp-eval-label"><i class="fas fa-arrow-alt-circle-right mr-1"></i>Tindak Lanjut &amp; Rekomendasi</div>
<div class="kp-eval-text"><?=!empty($r['tindak_lanjut'])?nl2br(htmlspecialchars($r['tindak_lanjut'])):'<span class="text-muted font-italic">Belum diisi</span>'?></div>
</div>
</div>
<?php endif;?>
<div class="pt-2 border-top d-flex flex-wrap align-items-center" style="gap:6px;">
<?php if($is_editable):?>
<button class="btn btn-warning btn-sm px-2 font-weight-bold btn-edit" data-row='<?=htmlspecialchars(json_encode($r, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE),ENT_QUOTES,'UTF-8')?>' title="Edit" style="border-radius:6px;font-size:11.5px;"><i class="fas fa-edit mr-1"></i>Edit</button>
<button class="btn btn-danger btn-sm px-2 font-weight-bold btn-del" data-id="<?=$r['id']?>" data-prog="<?=htmlspecialchars($r['program'])?>" title="Hapus" style="border-radius:6px;font-size:11.5px;"><i class="fas fa-trash mr-1"></i>Hapus</button>
<?php endif;?>
</div>
</div>
</div>
<?php endforeach;?>
</div>
</div>
<div id="proker-table-view" style="display:none">
<div class="table-responsive">
<table class="table table-sm table-hover mb-0" id="table-proker-kepala" style="width:100%">
<thead class="thead-light">
<tr>
<th class="text-center" style="width:44px">#</th>
<th style="min-width:150px">Komponen</th>
<th style="min-width:220px">Program</th>
<th style="min-width:90px">Kode RKJM</th>
<th class="text-center" style="min-width:120px">Status</th>
<?php if($is_editable):?><th class="text-center" style="min-width:150px">Aksi</th><?php endif;?>
</tr>
</thead>
<tbody>
<?php $no=1; foreach($rows as $r): $kom=$komponen_list[(int)$r['komponen']]??['nama'=>'-','ruang'=>''];
 $sv=(string)($r['status']??'belum_terlaksana'); if(!isset($status_opts[$sv])) $sv='belum_terlaksana';
 $search=strtolower(implode(' ', [$r['komponen'],$kom['nama'],$r['program'],$r['kegiatan'],$r['tujuan']??'',$r['indikator']??'',$r['penanggung_jawab']??'',($r['rkjm_kode']??''),$status_opts[$sv]]));
?>
<tr class="kp-main-row" data-search="<?=htmlspecialchars($search,ENT_QUOTES,'UTF-8')?>">
<td class="text-center">
<button type="button" class="btn btn-sm btn-kp-expand" data-target="kp-det-<?=(int)$r['id']?>" title="Tampilkan rincian"><i class="fas fa-plus"></i></button>
<span class="text-muted small"><?=$no++?></span>
</td>
<td><strong><?=$r['komponen']?>. <?=htmlspecialchars($kom['nama'])?></strong><br><small class="text-muted"><?=htmlspecialchars($kom['ruang']??'')?></small></td>
<td><?=htmlspecialchars($r['program'])?></td>
<td class="text-center"><?php if(!empty($r['rkjm_program_id'])):?><span class="badge badge-info"><?=htmlspecialchars(($r['rkjm_kode']??'')!==''?$r['rkjm_kode']:'RKJM')?></span><?php else:?><span class="badge badge-warning">Belum</span><?php endif;?></td>
<td class="text-center"><span class="badge <?=$status_badge[$sv]?>"><i class="fas <?=$status_icon[$sv]?>"></i> <?=htmlspecialchars($status_opts[$sv])?></span></td>
<?php if($is_editable):?>
<td class="text-center" style="white-space:nowrap">
<div class="d-inline-flex align-items-center" style="gap:4px">
<button class="btn btn-warning btn-sm btn-edit" data-row='<?=htmlspecialchars(json_encode($r, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE),ENT_QUOTES,'UTF-8')?>' title="Edit"><i class="fas fa-edit"></i></button>
<button class="btn btn-danger btn-sm btn-del" data-id="<?=$r['id']?>" data-prog="<?=htmlspecialchars($r['program'])?>" title="Hapus"><i class="fas fa-trash"></i></button>
</div>
</td>
<?php endif;?>
</tr>
<tr class="kp-detail-row" id="kp-det-<?=(int)$r['id']?>" style="display:none">
<td colspan="<?=$is_editable?6:5?>" class="p-0">
<div class="kp-detail-wrap">
<div class="kp-detail-grid">
<div class="kp-detail-item" style="grid-column:1/-1"><span class="kp-detail-label">Kegiatan</span><div class="kp-detail-val"><?=nl2br(htmlspecialchars($r['kegiatan']??'-'))?></div></div>
<div class="kp-detail-item"><span class="kp-detail-label">Tujuan</span><div class="kp-detail-val"><?=nl2br(htmlspecialchars($r['tujuan']??'-'))?></div></div>
<div class="kp-detail-item"><span class="kp-detail-label">Indikator Keberhasilan</span><div class="kp-detail-val"><?=nl2br(htmlspecialchars($r['indikator']??'-'))?></div></div>
<div class="kp-detail-item"><span class="kp-detail-label">Target</span><div class="kp-detail-val"><?=htmlspecialchars($r['target']??'-')?></div></div>
<div class="kp-detail-item"><span class="kp-detail-label">Waktu</span><div class="kp-detail-val"><?=!empty($r['waktu_mulai'])?formatDateDMY($r['waktu_mulai']):(!empty($r['waktu'])?htmlspecialchars($r['waktu']):'-')?><?=!empty($r['waktu_selesai'])?' s/d '.formatDateDMY($r['waktu_selesai']):''?></div></div>
<div class="kp-detail-item"><span class="kp-detail-label">Penanggung Jawab</span><div class="kp-detail-val"><?=htmlspecialchars($r['penanggung_jawab']??'-')?></div></div>
<div class="kp-detail-item"><span class="kp-detail-label">Anggaran / Sumber Dana</span><div class="kp-detail-val"><?=($r['anggaran']??0)>0?'Rp '.number_format((float)$r['anggaran'],0,',','.'):'-'?><?=!empty($r['sumber_dana'])?' ('.htmlspecialchars($r['sumber_dana']).')':''?></div></div>
<div class="kp-detail-item" style="grid-column:1/-1"><span class="kp-detail-label">Evaluasi &amp; Tindak Lanjut</span><div class="kp-detail-val"><?php if($sv==='terlaksana'):?><strong>Evaluasi:</strong> <?=nl2br(htmlspecialchars($r['evaluasi']??'-'))?><br><strong>Tindak Lanjut:</strong> <?=nl2br(htmlspecialchars($r['tindak_lanjut']??'-'))?><?php endif;?></div></div>
</div>
</div>
</td>
</tr>
<?php endforeach;?>
</tbody>
</table>
</div>
</div>
<?php endif;?>
</div>
</div>

</div>
</section>
</div>

<?php if($is_editable):?>

<!-- Modal Pengaturan Cetak PKM (dipakai cetak_program_kerja.php) -->
<div class="modal fade" id="pkmDocModal" tabindex="-1" role="dialog" aria-hidden="true">
<div class="modal-dialog modal-lg" role="document">
<div class="modal-content">
<div class="modal-header"><h5 class="modal-title"><i class="fas fa-cog mr-1"></i>Pengaturan Dokumen Program Kerja</h5><button type="button" class="close" data-dismiss="modal"><span>&times;</span></button></div>
<form method="POST">
<div class="modal-body">
<?php
$pk = $pkm_doc ?: [];
$pkVal = function(string $k) use ($pk) { return htmlspecialchars((string)($pk[$k] ?? ''), ENT_QUOTES, 'UTF-8'); };
$pk_ed = function(string $k) use ($pk, $school_profile, $tahun_ajaran) {
    $v = trim((string)($pk[$k] ?? ''));
    if ($v === '') $v = pkmDefaultNarasi($k, $school_profile, $tahun_ajaran);
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
};
$pk_rkjm_id = $pkm_doc && !empty($pkm_doc['rkjm_document_id']) ? (int)$pkm_doc['rkjm_document_id'] : $rkjm_doc_id;
?>
<div class="alert alert-info py-2 small mb-3"><i class="fas fa-info-circle mr-1"></i>Pengaturan ini dipakai saat mencetak <strong>Program Kerja Madrasah</strong> (tombol PDF). Jika tidak diisi, dokumen memakai contoh narasi Program Kerja Madrasah.</div>
<div class="row">
<div class="col-md-6"><div class="form-group"><label>Dokumen RKJM Acuan</label>
<select name="kp_rkjm_document_id" class="form-control">
<option value="">-- Pilih Dokumen RKJM --</option>
<?php foreach($rkjm_docs as $rd): ?>
<option value="<?=(int)$rd['id']?>" <?=$pk_rkjm_id==(int)$rd['id']?'selected':''?>>RKJM <?=(int)$rd['tahun_awal']?>-<?=(int)$rd['tahun_akhir']?><?php if(!empty($rd['nomor_dokumen'])):?> | <?=htmlspecialchars((string)$rd['nomor_dokumen'])?><?php endif;?></option>
<?php endforeach; ?>
</select></div></div>
<div class="col-md-6"><div class="form-group"><label>Nomor Dokumen PKM</label><input type="text" name="kp_nomor" class="form-control" value="<?=$pkVal('nomor_dokumen')?>" placeholder="Opsional"></div></div>
</div>
<div class="row">
<div class="col-md-4"><div class="form-group"><label>Tanggal Penyusunan</label><input type="date" name="kp_tanggal" class="form-control" value="<?=$pkVal('tanggal_penyusunan')?>"></div></div>
<div class="col-md-4"><div class="form-group"><label>Kecamatan</label><input type="text" name="kp_kecamatan" class="form-control" value="<?=$pkVal('kecamatan')?>" placeholder="cth: Kec. Mayong"></div></div>
<div class="col-md-4"><div class="form-group"><label>Nama Pengawas Madrasah</label><input type="text" name="kp_pengawas" class="form-control" value="<?=$pkVal('nama_pengawas')?>" placeholder="Nama pengawas madrasah"></div></div>
</div>
<div class="form-group"><label>Kata Pengantar</label><textarea id="pkm_kata_pengantar" name="kp_kata_pengantar" class="form-control pkm-editor" rows="5" placeholder="Boleh kosong; memakai contoh narasi Program Kerja Madrasah bila kosong."><?= $pk_ed('kata_pengantar') ?></textarea></div>
<div class="form-group"><label>Latar Belakang</label><textarea id="pkm_latar_belakang" name="kp_latar_belakang" class="form-control pkm-editor" rows="5" placeholder="Boleh kosong; memakai contoh narasi Program Kerja Madrasah bila kosong."><?= $pk_ed('latar_belakang') ?></textarea></div>
<div class="form-group"><label>Dasar Penyusunan (Dasar Hukum)</label><textarea id="pkm_dasar_penyusunan" name="kp_dasar_penyusunan" class="form-control pkm-editor" rows="5" placeholder="Boleh kosong; memakai contoh narasi Program Kerja Madrasah bila kosong."><?= $pk_ed('dasar_penyusunan') ?></textarea></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button><button type="submit" name="save_pkm_doc" class="btn btn-primary">Simpan Pengaturan</button></div>
</form>
</div>
</div>
</div>

<?php
$rkjmSelectOptions='<option value="">-- Tidak terhubung RKJM (input manual) --</option>';
foreach($rkjm_options as $docOpt){
 $rkjmSelectOptions.='<optgroup label="RKJM '.htmlspecialchars($docOpt['periode'].($docOpt['nomor']!==''?' | '.$docOpt['nomor']:''),ENT_QUOTES,'UTF-8').'">';
 foreach($docOpt['programs'] as $p){
  $label=($p['kode']!==''?$p['kode'].' - ':'').$p['nama'];
  $rkjmSelectOptions.='<option value="'.(int)$p['id'].'"'
   .' data-doc="'.(int)$docOpt['id'].'"'
   .' data-komponen="'.(int)$p['komponen'].'"'
   .' data-program="'.htmlspecialchars($p['nama'],ENT_QUOTES,'UTF-8').'"'
   .' data-kegiatan="'.htmlspecialchars($p['kegiatan'],ENT_QUOTES,'UTF-8').'"'
   .' data-tujuan="'.htmlspecialchars($p['tujuan'],ENT_QUOTES,'UTF-8').'"'
   .' data-indikator="'.htmlspecialchars($p['indikator'],ENT_QUOTES,'UTF-8').'"'
   .' data-target="'.htmlspecialchars($p['target'],ENT_QUOTES,'UTF-8').'"'
   .' data-pj="'.htmlspecialchars($p['pj'],ENT_QUOTES,'UTF-8').'"'
   .' data-anggaran="'.(float)$p['anggaran'].'"'
   .' data-sumber="'.htmlspecialchars($p['sumber'],ENT_QUOTES,'UTF-8').'"'
   .'>'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</option>';
 }
 $rkjmSelectOptions.='</optgroup>';
}
?>
<div class="modal fade" id="addModal" tabindex="-1" role="dialog" aria-hidden="true">
<div class="modal-dialog modal-xl" role="document">
<div class="modal-content">
<div class="modal-header"><h5 class="modal-title">Tambah Program Kerja</h5><button type="button" class="close" data-dismiss="modal"><span>&times;</span></button></div>
<form method="POST" enctype="multipart/form-data">
<div class="modal-body">
<div class="alert alert-info py-2 small mb-3"><i class="fas fa-link mr-1"></i>Pilih <strong>Program RKJM</strong> agar baris ini tercatat sebagai penjabaran RKJM. Komponen, kegiatan, tujuan, indikator, target, anggaran, dan sumber dana terisi otomatis dari RKJM.</div>
<div class="row">
<div class="col-md-12"><div class="form-group"><label>Program RKJM (induk)</label><select name="rkjm_program_id" class="form-control rkjm-pick"><?=$rkjmSelectOptions?></select><input type="hidden" name="rkjm_document_id" value=""></div></div>
</div>
<div class="row">
<div class="col-md-3"><div class="form-group"><label>Komponen *</label><select name="komponen" class="form-control" required><option value="">-- Pilih --</option><?php foreach($komponen_list as $k=>$v):?><option value="<?=$k?>"><?=$k?>. <?=htmlspecialchars($v['nama'])?></option><?php endforeach;?></select></div></div>
<div class="col-md-3"><div class="form-group"><label>Program *</label><select name="program" id="add_program_sel" class="form-control" required><option value="">-- Pilih Program --</option></select></div></div>
<div class="col-md-3"><div class="form-group"><label>Waktu Mulai</label><input type="date" name="waktu_mulai" class="form-control"></div></div>
<div class="col-md-3"><div class="form-group"><label>Waktu Selesai</label><input type="date" name="waktu_selesai" class="form-control"></div></div>
</div>
<div class="row">
<div class="col-md-3"><div class="form-group"><label>Kegiatan *</label><textarea id="add_kegiatan" name="kegiatan" class="form-control" rows="3" readonly required placeholder="Pilih Program dulu"></textarea></div></div>
<div class="col-md-3"><div class="form-group"><label>Tujuan</label><textarea id="add_tujuan" name="tujuan" class="form-control" rows="3" readonly placeholder="Auto"></textarea></div></div>
<div class="col-md-3"><div class="form-group"><label>Indikator Keberhasilan</label><textarea id="add_indikator" name="indikator" class="form-control" rows="3" readonly placeholder="Auto"></textarea></div></div>
<div class="col-md-3"><div class="form-group"><label>Target</label><input type="text" id="add_target" name="target" class="form-control" placeholder="cth: 100%, 90%, selesai tepat waktu"></div></div>
</div>

<div class="row">
<div class="col-md-4"><div class="form-group"><label>Penanggung Jawab</label><select name="penanggung_jawab" class="form-control"><option value="">-- Pilih Jabatan --</option><?php foreach(getJabatanList($pdo) as $j):?><option value="<?=htmlspecialchars($j['nama_jabatan'])?>"><?=htmlspecialchars($j['nama_jabatan'])?></option><?php endforeach;?></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Anggaran (Rp)</label><input type="text" name="anggaran" class="form-control uang" placeholder="0"></div></div>
<div class="col-md-4"><div class="form-group"><label>Sumber Dana</label><input type="text" name="sumber_dana" class="form-control" placeholder="BOS / BOP / Komite"></div></div>
</div>

<div class="row">
<div class="col-md-6"><div class="form-group"><label>Evaluasi</label><textarea name="evaluasi" id="add_evaluasi" class="form-control" rows="3" placeholder="Diisi setelah program terlaksana"></textarea></div></div>
<div class="col-md-6"><div class="form-group"><label>Tindak Lanjut</label><textarea name="tindak_lanjut" id="add_tindak_lanjut" class="form-control" rows="3" placeholder="Rekomendasi tindak lanjut"></textarea></div></div>
</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button><button type="submit" name="add_program" class="btn btn-primary">Simpan</button></div>
</form>
</div>
</div>
</div>

<div class="modal fade" id="editModal" tabindex="-1" role="dialog" aria-hidden="true">
<div class="modal-dialog modal-xl" role="document">
<div class="modal-content">
<div class="modal-header"><h5 class="modal-title">Edit Program Kerja</h5><button type="button" class="close" data-dismiss="modal"><span>&times;</span></button></div>
<form method="POST" enctype="multipart/form-data" id="editForm">
<input type="hidden" name="id" id="edit_id">
<div class="modal-body">
<div class="row">
<div class="col-md-12"><div class="form-group"><label>Program RKJM (induk)</label><select name="rkjm_program_id" class="form-control rkjm-pick"><?=$rkjmSelectOptions?></select><input type="hidden" name="rkjm_document_id" value=""></div></div>
</div>
<div class="row">
<div class="col-md-3"><div class="form-group"><label>Komponen *</label><select name="komponen" id="edit_komponen" class="form-control" required><option value="">-- Pilih --</option><?php foreach($komponen_list as $k=>$v):?><option value="<?=$k?>"><?=$k?>. <?=htmlspecialchars($v['nama'])?></option><?php endforeach;?></select></div></div>
<div class="col-md-3"><div class="form-group"><label>Program *</label><select name="program" id="edit_program_sel" class="form-control" required><option value="">-- Pilih Program --</option></select></div></div>
<div class="col-md-3"><div class="form-group"><label>Waktu Mulai</label><input type="date" name="waktu_mulai" id="edit_waktu_mulai" class="form-control"></div></div>
<div class="col-md-3"><div class="form-group"><label>Waktu Selesai</label><input type="date" name="waktu_selesai" id="edit_waktu_selesai" class="form-control"></div></div>
</div>
<div class="row">
<div class="col-md-3"><div class="form-group"><label>Kegiatan *</label><textarea id="edit_kegiatan" name="kegiatan" class="form-control" rows="3" readonly required placeholder="Pilih Program dulu"></textarea></div></div>
<div class="col-md-3"><div class="form-group"><label>Tujuan</label><textarea id="edit_tujuan" name="tujuan" class="form-control" rows="3" readonly placeholder="Auto"></textarea></div></div>
<div class="col-md-3"><div class="form-group"><label>Indikator Keberhasilan</label><textarea id="edit_indikator" name="indikator" class="form-control" rows="3" readonly placeholder="Auto"></textarea></div></div>
<div class="col-md-3"><div class="form-group"><label>Target</label><input type="text" name="target" id="edit_target" class="form-control" placeholder="cth: 100%, 90%, selesai tepat waktu"></div></div>
</div>

<div class="row">
<div class="col-md-4"><div class="form-group"><label>Penanggung Jawab</label><select name="penanggung_jawab" id="edit_pj" class="form-control"><option value="">-- Pilih Jabatan --</option><?php foreach(getJabatanList($pdo) as $j):?><option value="<?=htmlspecialchars($j['nama_jabatan'])?>"><?=htmlspecialchars($j['nama_jabatan'])?></option><?php endforeach;?></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Anggaran (Rp)</label><input type="text" name="anggaran" id="edit_anggaran" class="form-control"></div></div>
<div class="col-md-4"><div class="form-group"><label>Sumber Dana</label><input type="text" name="sumber_dana" id="edit_sumber" class="form-control"></div></div>
</div>

<div class="row">
<div class="col-md-6"><div class="form-group"><label>Evaluasi</label><textarea name="evaluasi" id="edit_evaluasi" class="form-control" rows="3" placeholder="Diisi setelah program terlaksana"></textarea></div></div>
<div class="col-md-6"><div class="form-group"><label>Tindak Lanjut</label><textarea name="tindak_lanjut" id="edit_tindak_lanjut" class="form-control" rows="3" placeholder="Rekomendasi tindak lanjut"></textarea></div></div>
</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button><button type="submit" name="update_program" class="btn btn-primary">Update</button></div>
</form>
</div>
</div>
</div>

<form id="delForm" method="POST" style="display:none"><input type="hidden" name="id" id="del_id"><input type="hidden" name="delete_program" value="1"></form>
<?php endif;?>

<?php include '../templates/footer.php'; ?>
<script>
var matriks=<?=json_encode($matriks ?? [], JSON_UNESCAPED_UNICODE|JSON_HEX_APOS|JSON_HEX_QUOT)?>;

function idxByProgram(k, prog){ var list=matriks[k]||matriks[String(k)]||[]; for(var i=0;i<list.length;i++) if((list[i].program||'').trim()===String(prog).trim()) return i; return -1; }
function prokerGrow(scope){ $(scope).find('textarea').each(function(){ this.style.height='auto'; this.style.height=(this.scrollHeight)+'px'; }); }
function syncMatriksAdd(){
 var k=$('#addModal select[name="komponen"]').val(); var prog=$('#add_program_sel').val();
 if(!k || !prog){ $('#add_kegiatan,#add_tujuan,#add_indikator,#add_target').val('');  prokerGrow('#addModal'); return; }
 var idx=idxByProgram(k,prog); if(idx<0) return;
 var m=matriks[k][idx]||matriks[String(k)][idx];
 $('#add_kegiatan').val(m.kegiatan||'');
 $('#add_tujuan').val(m.tujuan||'');
 $('#add_indikator').val(m.indikator||''); if(!$('#add_target').val()) $('#add_target').val(m.target||'');
 prokerGrow('#addModal');
}
function syncMatriksEdit(){
 var k=$('#edit_komponen').val(); var prog=$('#edit_program_sel').val();
 if(!k || !prog){ $('#edit_kegiatan,#edit_tujuan,#edit_indikator,#edit_target').val('');  prokerGrow('#editModal'); return; }
 var idx=idxByProgram(k,prog); if(idx<0) return;
 var m=matriks[k][idx]||matriks[String(k)][idx];
 $('#edit_kegiatan').val(m.kegiatan||'');
 $('#edit_tujuan').val(m.tujuan||'');
 $('#edit_indikator').val(m.indikator||''); $('#edit_target').val(m.target||'');
 prokerGrow('#editModal');
}
function fillProgram(k, selId, cur){
 var $s=$(selId); $s.empty().append('<option value="">-- Pilih Program --</option>');
 var list=matriks[k]||matriks[String(k)]||[];
 list.forEach(function(r){ $s.append($('<option>').val(r.program).text(r.program)); });
 if(cur){
  if($s.find('option').filter(function(){return $(this).val()===cur;}).length===0) $s.append($('<option>').val(cur).text(cur));
  $s.val(cur);
 }
}
function rkjmApply(scope){
 var $s=$(scope).find('.rkjm-pick'); var $opt=$s.find('option:selected');
 var pid=$s.val();
 $(scope).find('input[name="rkjm_document_id"]').val(pid?($opt.data('doc')||''):'');
 if(!pid){ return; }
 var komp=$opt.data('komponen')||'';
 $(scope).find('select[name="komponen"],#edit_komponen').val(String(komp));
 var prog=$opt.data('program')||'';
 var $ps=$(scope).find('select[name="program"],#edit_program_sel');
 $ps.empty().append($('<option>').val('').text('-- Pilih Program --'));
 $ps.append($('<option>').val(prog).text(prog));
 $ps.val(prog);
 $(scope).find('textarea[name="kegiatan"]').val($opt.data('kegiatan')||'');
 $(scope).find('textarea[name="tujuan"]').val($opt.data('tujuan')||'');
 $(scope).find('textarea[name="indikator"]').val($opt.data('indikator')||'');
 $(scope).find('input[name="target"]').val($opt.data('target')||'');
 $(scope).find('input[name="anggaran"]').val(fmtRupiah($opt.data('anggaran')||''));
 $(scope).find('input[name="sumber_dana"]').val($opt.data('sumber')||'');
 var pj=$opt.data('pj')||'';
 if(pj) $(scope).find('select[name="penanggung_jawab"]').val(pj);
 if(window.GDSRefresh){ try{ GDSRefresh($(scope).find('select[name="komponen"],#edit_komponen')); GDSRefresh($(scope).find('select[name="program"],#edit_program_sel')); GDSRefresh($(scope).find('select[name="penanggung_jawab"]')); }catch(e){} }
 prokerGrow(scope);
}
function rkjmAfterOpen(scope){
 if(window.GDSRefresh){ try{ GDSRefresh($(scope).find('.rkjm-pick')); GDSRefresh($(scope).find('select[name="penanggung_jawab"]')); }catch(e){} }
}
 $(document).on('change','#addModal select[name="komponen"]',function(){ var k=$(this).val(); fillProgram(k,'#add_program_sel',''); $('#addModal .rkjm-pick').val(''); $('#addModal input[name="rkjm_document_id"]').val(''); $('#add_kegiatan,#add_tujuan,#add_indikator,#add_target').val('');  });
 $(document).on('change','#edit_komponen',function(){ var k=$(this).val(); fillProgram(k,'#edit_program_sel',''); $('#editModal .rkjm-pick').val(''); $('#editModal input[name="rkjm_document_id"]').val(''); $('#edit_kegiatan,#edit_tujuan,#edit_indikator,#edit_target').val('');  });
 $(document).on('change','#add_program_sel',syncMatriksAdd);
 $(document).on('change','#edit_program_sel',syncMatriksEdit);
 $(document).on('change','.rkjm-pick',function(){ rkjmApply($(this).closest('.modal')); });
 $(document).on('shown.bs.modal','#addModal',function(){ prokerGrow('#addModal'); rkjmAfterOpen('#addModal'); });
 $(document).on('shown.bs.modal','#editModal',function(){ prokerGrow('#editModal'); rkjmAfterOpen('#editModal'); });
 $(document).on('shown.bs.modal','#pkmDocModal',function(){ initPkmEditors(); });
 function pkmVal(name){
  var $ta=$('#pkmDocModal textarea[name="'+name+'"]');
  if(!$ta.length) return '';
  if(typeof tinymce!=='undefined'){ var ed=tinymce.get($ta.attr('id')); if(ed) return ed.getContent(); }
  return $ta.val();
 }
 function initPkmEditors(){
  if(typeof tinymce==='undefined') return;
  $('#pkmDocModal .pkm-editor').each(function(){
   if($(this).next('.tox').length>0) return;
   var $ta=$(this);
   tinymce.init({
    selector: '#'+$(this).attr('id'),
    height:260,
    menubar:false,
    branding:false,
    promotion:false,
    license_key:'gpl',
    plugins:'lists link table code fullscreen',
    toolbar:'undo redo | blocks | bold italic underline strikethrough | bullist numlist | alignleft aligncenter alignright alignjustify | table | link hr | removeformat | code fullscreen',
    block_formats:'Paragraf=p; Heading 3=h3; Heading 4=h4; Kutipan=blockquote',
    formats:{ underline:{inline:'u',exact:true}, strikethrough:{inline:'s',exact:true} },
    content_style:"body{font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;font-size:14px;line-height:1.55;margin:10px 12px;color:#2b3252}"
      +" p{margin:0 0 8px}"
      +" ul{list-style:disc outside;padding-left:24px;margin:0 0 8px}"
      +" ol{list-style:decimal outside;padding-left:24px;margin:0 0 8px}"
      +" li{margin-bottom:2px}"
      +" blockquote{border-left:3px solid #d9def8;margin:0 0 8px;padding:4px 12px;color:#4b54a6}",
    setup:function(editor){ editor.on('change keyup',function(){ editor.save(); }); }
   });
  });
 }
 $(document).on('submit','#pkmDocModal form',function(){
  if(typeof tinymce!=='undefined') tinymce.triggerSave();
 });
function fmtRupiah(v){
 var s=(v+'').trim();
 if(/^\d+\.\d{1,2}$/.test(s)) s=s.split('.')[0];
 s=s.replace(/\D/g,'').replace(/^0+(?=\d)/,'');
 return s? s.replace(/\B(?=(\d{3})+(?!\d))/g,".") : '';
}
function bindRupiah(sel){ $(document).on('input', sel, function(){ var p=this.selectionStart, l=this.value.length; this.value=fmtRupiah(this.value); }); $(document).on('blur', sel, function(){ this.value=fmtRupiah(this.value); }); }
$(document).ready(function(){
 bindRupiah('input[name="anggaran"]'); bindRupiah('#edit_anggaran');
 $('form').on('submit', function(){ $(this).find('input[name="anggaran"]').each(function(){ this.value=this.value.replace(/\D/g,''); }); });
 $(document).on('click','#btn-toggle-view',function(){
  var $b=$(this), view=$b.data('view'), toTable=(view==='timeline');
  $('#proker-timeline-view').toggle(!toTable);
  $('#proker-table-view').toggle(toTable);
  $b.data('view', toTable?'table':'timeline')
    .html(toTable ? '<i class="fas fa-stream mr-1"></i>Timeline' : '<i class="fas fa-table mr-1"></i>Tabel Ringkas');
 });
 $(document).on('click','.btn-kp-expand',function(){
  var $b=$(this), $row=$('#'+$b.data('target')), open=$row.is(':visible');
  $row.toggle(!open);
  $b.toggleClass('is-open',!open);
  $b.find('i').toggleClass('fa-plus',open).toggleClass('fa-minus',!open);
 });
 <?php if($message):?>Swal.fire({icon:'<?= $message['type']=='success'?'success':'error'?>',title:'<?= addslashes($message['text'])?>', timer:2000, showConfirmButton:false});<?php endif;?>
  $(document).on('click','.btn-edit',function(){
   var r=$(this).data('row'); if(typeof r==='string') try{r=JSON.parse(r)}catch(e){r=$(this).attr('data-row'); r=JSON.parse(r)}
   $('#edit_id').val(r.id);
   $('#edit_komponen').val(r.komponen);
   fillProgram(r.komponen,'#edit_program_sel',r.program);
   if(r.rkjm_program_id){
    $('#editModal .rkjm-pick').val(String(r.rkjm_program_id));
    $('#editModal input[name="rkjm_document_id"]').val(r.rkjm_document_id||'');
    rkjmApply('#editModal');
   } else {
    $('#editModal .rkjm-pick').val('');
    $('#editModal input[name="rkjm_document_id"]').val('');
    syncMatriksEdit();
   }
   // Nilai tersimpan menang atas isian otomatis.
   if($('#edit_program_sel').find('option').filter(function(){return $(this).val()===(r.program||'');}).length===0) $('#edit_program_sel').append($('<option>').val(r.program).text(r.program));
   $('#edit_program_sel').val(r.program);
   $('#edit_kegiatan').val(r.kegiatan||$('#edit_kegiatan').val()||'');
   $('#edit_tujuan').val(r.tujuan||$('#edit_tujuan').val()||'');
   $('#edit_indikator').val(r.indikator||$('#edit_indikator').val()||'');
   if(r.target) $('#edit_target').val(r.target);
   $('#edit_waktu_mulai').val(r.waktu_mulai||r.waktu||''); $('#edit_waktu_selesai').val(r.waktu_selesai||'');
   $('#edit_pj').val(r.penanggung_jawab); $('#edit_anggaran').val(fmtRupiah(r.anggaran)); $('#edit_sumber').val(r.sumber_dana);
   $('#edit_evaluasi').val(r.evaluasi||''); $('#edit_tindak_lanjut').val(r.tindak_lanjut||'');
   if (window.GDSRefresh) {
    try {
     GDSRefresh($('#edit_komponen'));
     GDSRefresh($('#edit_program_sel'));
     GDSRefresh($('#edit_pj'));
    } catch(e){}
   }
   $('#editModal').modal('show');
   setTimeout(function(){
    if (window.GDSRefresh) {
     try {
      GDSRefresh($('#edit_komponen'));
      GDSRefresh($('#edit_program_sel'));
      GDSRefresh($('#edit_pj'));
     } catch(e){}
    }
   }, 120);
  });
  $(document).on('click','.btn-del',function(){
  var id=$(this).data('id'), prog=$(this).data('prog');
  Swal.fire({title:'Hapus?',text:'Hapus program "'+prog+'"?',icon:'warning',showCancelButton:true,confirmButtonColor:'#d33',confirmButtonText:'Ya, Hapus'}).then(function(res){ if(res.isConfirmed){ $('#del_id').val(id); $('#delForm').submit(); }});
 });
  function buildUrl(){
   var p=[];
   var k=$('#filter-komponen').val(); if(k&&k!='0') p.push('komponen='+k);
   var s=$('#filter-sinkron').val(); if(s) p.push('sinkron='+encodeURIComponent(s));
   var rd=$('#filter-rkjm-doc').val(); if(rd) p.push('rkjm_doc='+rd);
   return p.length?'?'+p.join('&'):location.pathname;
  }
 $('#filter-komponen,#filter-sinkron,#filter-rkjm-doc').on('change',function(){ location.href=buildUrl(); });
});
</script>
