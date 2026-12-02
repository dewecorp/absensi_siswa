"use strict";

// DropzoneJS
if(window.Dropzone) {
  Dropzone.autoDiscover = false;
}

// Confirm box (SweetAlert2, konsisten dengan alert konfirmasi lain)
(function() {
  function tampilkanKonfirmasi(el) {
    var teks = el.getAttribute('data-confirm');
    if (!teks) {
      return true;
    }

    // Format lama: "Judul|Isi". Format baru: data-confirm-title terpisah.
    var judul = el.getAttribute('data-confirm-title');
    var isi = teks;
    if (!judul && teks.indexOf('|') !== -1) {
      var bagian = teks.split('|');
      judul = bagian[0];
      isi = bagian.slice(1).join('|');
    }
    judul = judul || 'Konfirmasi';

    var tombol = el.getAttribute('data-confirm-button') || 'Ya, Lanjutkan';
    var bahaya = el.getAttribute('data-confirm-danger') === '1';

    if (!window.Swal) {
      return window.confirm(judul + '\n\n' + isi);
    }

    Swal.fire({
      icon: bahaya ? 'warning' : 'question',
      title: judul,
      text: isi,
      showCancelButton: true,
      confirmButtonText: tombol,
      cancelButtonText: 'Batal',
      confirmButtonColor: bahaya ? '#d33' : '#3085d6',
      cancelButtonColor: '#6c757d',
      reverseButtons: true
    }).then(function(hasil) {
      if (!hasil.isConfirmed) {
        return;
      }
      if (el.tagName === 'FORM') {
        el.submit();
      } else {
        el.dataset.confirmed = '1';
        el.click();
      }
    });
    return false;
  }

  $(document).on('submit', 'form[data-confirm]', function(e) {
    if (this.dataset.confirmed === '1') {
      delete this.dataset.confirmed;
      return;
    }
    if (!tampilkanKonfirmasi(this)) {
      e.preventDefault();
    }
  });

  $(document).on('click', 'a[data-confirm], button[data-confirm]', function(e) {
    if (this.dataset.confirmed === '1') {
      delete this.dataset.confirmed;
      return;
    }
    if (!tampilkanKonfirmasi(this)) {
      e.preventDefault();
    }
  });
})();

// Global
$(function() {
  let sidebar_nicescroll_opts = {
    cursorcolor: "#c3cad6",
    cursorwidth: "5px",
    cursorborder: "none",
    cursorborderradius: "999px",
    cursoropacitymin: 0,
    cursoropacitymax: .8,
    background: "transparent",
    railpadding: { top: 0, right: 2, left: 0, bottom: 0 },
    autohidemode: false,
    smoothscroll: true,
    zindex: 892
  }, now_layout_class = null;

  var sidebar_sticky = function() {
    if($("body").hasClass('layout-2')) {
      $("body.layout-2 #sidebar-wrapper").stick_in_parent({
        parent: $('body')
      });
      $("body.layout-2 #sidebar-wrapper").stick_in_parent({recalc_every: 1});
    }
  }
  sidebar_sticky();

  var sidebar_nicescroll;
  var update_sidebar_nicescroll_timer = null;
  var update_sidebar_nicescroll = function() {
    if (update_sidebar_nicescroll_timer != null) {
      clearTimeout(update_sidebar_nicescroll_timer);
      update_sidebar_nicescroll_timer = null;
    }
    update_sidebar_nicescroll_timer = setTimeout(function() {
      try {
        var $ms = $('.main-sidebar');
        if (!$ms.length) return;
        var live = $ms.getNiceScroll();
        if (live && live.length) live.resize();
      } catch (e) { /* noop */ }
      update_sidebar_nicescroll_timer = null;
    }, 220);
  }

  var sidebar_refresh_scroll_state = function() {
    var open = $('.main-sidebar .sidebar-menu li.active > .dropdown-menu:visible').length > 0;
    if (open) {
      $('body').addClass('sidebar-scroll-on');
    } else {
      $('body').removeClass('sidebar-scroll-on');
    }
    update_sidebar_nicescroll();
  };

  var sidebar_dropdown = function() {
    if($(".main-sidebar").length) {
      $(".main-sidebar").niceScroll(sidebar_nicescroll_opts);
      sidebar_nicescroll = $(".main-sidebar").getNiceScroll();

      $(".main-sidebar .sidebar-menu li a.has-dropdown").off('click').on('click', function() {
        var me     = $(this);
        var parent = me.parent();
        var active = parent.hasClass("active");

        // Tandai user sudah berinteraksi agar auto-restore saat load tidak menimpa pilihan user.
        window.__svSidebarUserToggled = true;

        // Close all other active menus
        $('.main-sidebar .sidebar-menu li.active').not(parent).each(function() {
          $(this).removeClass('active');
          $(this).find('> .dropdown-menu').slideUp(200, function() {
            sidebar_refresh_scroll_state();
          });
        });

        // Toggle the clicked menu
        if(active) {
          parent.removeClass('active');
          parent.find('> .dropdown-menu').slideUp(200, function() {
            sidebar_refresh_scroll_state();
          });
        }else{
          parent.addClass('active');
          parent.find('> .dropdown-menu').slideDown(200, function() {
            sidebar_refresh_scroll_state();
            if (typeof window.ensureSidebarActiveMenuVisible === 'function') {
              // restoreActive=false: menu induk lain yang anaknya masih aktif
              // tidak boleh ikut terbuka dan menimpa menu yang baru dibuka.
              window.ensureSidebarActiveMenuVisible(false, me[0]);
            }
          });
        }

        return false;
      });

      $('.main-sidebar .sidebar-menu li.active > .dropdown-menu').slideDown(200, function() {
        sidebar_refresh_scroll_state();
        if (typeof window.ensureSidebarActiveMenuVisible === 'function') {
          window.ensureSidebarActiveMenuVisible();
        }
        return false;
      });
      sidebar_refresh_scroll_state();
    }
  }
  sidebar_dropdown();

  if($("#top-5-scroll").length) {
    $("#top-5-scroll").css({
      height: 315
    }).niceScroll();
  }

  $(".main-content").css({
    minHeight: $(window).outerHeight() - 108
  })

  $(".nav-collapse-toggle").click(function() {
    $(this).parent().find('.navbar-nav').toggleClass('show');
    return false;
  });

  $(document).on('click', function(e) {
    $(".nav-collapse .navbar-nav").removeClass('show');
  });

  var toggle_sidebar_mini = function(mini) {
    let body = $('body');

    if(!mini) {
      body.removeClass('sidebar-mini');
      $(".main-sidebar").css({
        overflow: 'hidden'
      });
      setTimeout(function() {
        $(".main-sidebar").niceScroll(sidebar_nicescroll_opts);
        sidebar_nicescroll = $(".main-sidebar").getNiceScroll();
      }, 500);
      $(".main-sidebar .sidebar-menu > li > ul .dropdown-title").remove();
      $(".main-sidebar .sidebar-menu > li > a").removeAttr('data-toggle');
      $(".main-sidebar .sidebar-menu > li > a").removeAttr('data-original-title');
      $(".main-sidebar .sidebar-menu > li > a").removeAttr('title');
    }else{
      body.addClass('sidebar-mini');
      body.removeClass('sidebar-show');
      sidebar_nicescroll.remove();
      sidebar_nicescroll = null;
      $(".main-sidebar .sidebar-menu > li").each(function() {
        let me = $(this);

        if(me.find('> .dropdown-menu').length) {
          me.find('> .dropdown-menu').hide();
          me.find('> .dropdown-menu').prepend('<li class="dropdown-title pt-3">'+ me.find('> a').text() +'</li>');
        }else{
          me.find('> a').attr('data-toggle', 'tooltip');
          me.find('> a').attr('data-original-title', me.find('> a').text());
          $("[data-toggle='tooltip']").tooltip({
            placement: 'right'
          });
        }
      });
    }
  }

  $("[data-toggle='sidebar']").click(function() {
    var body = $("body"),
      w = $(window);

    if(w.outerWidth() <= 1024) {
      body.removeClass('search-show search-gone');
      if(body.hasClass('sidebar-gone')) {
        body.removeClass('sidebar-gone');
        body.addClass('sidebar-show');
      }else{
        body.addClass('sidebar-gone');
        body.removeClass('sidebar-show');
      }

      update_sidebar_nicescroll();
    }else{
      body.removeClass('search-show search-gone');
      if(body.hasClass('sidebar-mini')) {
        toggle_sidebar_mini(false);
      }else{
        toggle_sidebar_mini(true);
      }
    }

    return false;
  });

  var toggleLayout = function() {
    var w = $(window),
      layout_class = $('body').attr('class') || '',
      layout_classes = (layout_class.trim().length > 0 ? layout_class.split(' ') : '');

    if(layout_classes.length > 0) {
      layout_classes.forEach(function(item) {
        if(item.indexOf('layout-') != -1) {
          now_layout_class = item;
        }
      });
    }

    if(w.outerWidth() <= 1024) {
      if($('body').hasClass('sidebar-mini')) {
        toggle_sidebar_mini(false);
        $('.main-sidebar').niceScroll(sidebar_nicescroll_opts);
        sidebar_nicescroll = $(".main-sidebar").getNiceScroll();
      }

      $("body").addClass("sidebar-gone");
      $("body").removeClass("layout-2 layout-3 sidebar-mini sidebar-show");
      $("body").off('click touchend').on('click touchend', function(e) {
        if($(e.target).hasClass('sidebar-show') || $(e.target).hasClass('search-show')) {
          $("body").removeClass("sidebar-show");
          $("body").addClass("sidebar-gone");
          $("body").removeClass("search-show");

          update_sidebar_nicescroll();
        }
      });

      update_sidebar_nicescroll();

      if(now_layout_class == 'layout-3') {
        let nav_second_classes = $(".navbar-secondary").attr('class'),
          nav_second = $(".navbar-secondary");

        nav_second.attr('data-nav-classes', nav_second_classes);
        nav_second.removeAttr('class');
        nav_second.addClass('main-sidebar');

        let main_sidebar = $(".main-sidebar");
        main_sidebar.find('.container').addClass('sidebar-wrapper').removeClass('container');
        main_sidebar.find('.navbar-nav').addClass('sidebar-menu').removeClass('navbar-nav');
        main_sidebar.find('.sidebar-menu .nav-item.dropdown.show a').click();
        main_sidebar.find('.sidebar-brand').remove();
        main_sidebar.find('.sidebar-menu').before($('<div>', {
          class: 'sidebar-brand'
        }).append(
          $('<a>', {
            href: $('.navbar-brand').attr('href'),
          }).html($('.navbar-brand').html())
        ));
        setTimeout(function() {
          sidebar_nicescroll = main_sidebar.niceScroll(sidebar_nicescroll_opts);
          sidebar_nicescroll = main_sidebar.getNiceScroll();
        }, 700);

        sidebar_dropdown();
        $(".main-wrapper").removeClass("container");
      }
    }else{
      $("body").removeClass("sidebar-gone sidebar-show");
      if(now_layout_class)
        $("body").addClass(now_layout_class);

      let nav_second_classes = $(".main-sidebar").attr('data-nav-classes'),
        nav_second = $(".main-sidebar");

      if(now_layout_class == 'layout-3' && nav_second.hasClass('main-sidebar')) {
        nav_second.find(".sidebar-menu li a.has-dropdown").off('click');
        nav_second.find('.sidebar-brand').remove();
        nav_second.removeAttr('class');
        nav_second.addClass(nav_second_classes);

        let main_sidebar = $(".navbar-secondary");
        main_sidebar.find('.sidebar-wrapper').addClass('container').removeClass('sidebar-wrapper');
        main_sidebar.find('.sidebar-menu').addClass('navbar-nav').removeClass('sidebar-menu');
        main_sidebar.find('.dropdown-menu').hide();
        main_sidebar.removeAttr('style');
        main_sidebar.removeAttr('tabindex');
        main_sidebar.removeAttr('data-nav-classes');
        $(".main-wrapper").addClass("container");
        // if(sidebar_nicescroll != null)
        //   sidebar_nicescroll.remove();
      }else if(now_layout_class == 'layout-2') {
        $("body").addClass("layout-2");
      }else{
        update_sidebar_nicescroll();
      }
    }
  }
  toggleLayout();
  var toggleLayout_resize_timer = null;
  $(window).on('resize', function () {
    if (toggleLayout_resize_timer !== null)
      clearTimeout(toggleLayout_resize_timer);
    toggleLayout_resize_timer = setTimeout(function () {
      toggleLayout_resize_timer = null;
      toggleLayout();
    }, 350);
  });

  $("[data-toggle='search']").click(function() {
    var body = $("body");

    if(body.hasClass('search-gone')) {
      body.addClass('search-gone');
      body.removeClass('search-show');
    }else{
      body.removeClass('search-gone');
      body.addClass('search-show');
    }
  });

  // tooltip
  $("[data-toggle='tooltip']").tooltip();

  // popover
  $('[data-toggle="popover"]').popover({
    container: 'body'
  });

  // Select2
  if(jQuery().select2) {
    const select2Opts = $("select.select2").data('select2-opts')
    // Only initialize native <select> elements. Generated Select2 containers
    // also have the .select2 class; selecting them creates a second, empty UI.
    $("select.select2").select2(select2Opts || {});
  }

  // Global Select2 initializer for all <select> inside modals
  if(jQuery().select2) {
    $(document).on('shown.bs.modal', '.modal', function(e) {
      var $modal = $(this);
      $modal.find('select').each(function() {
        var $sel = $(this);
        // Skip jika sudah ada Select2 atau masuk blacklist
        if ($sel.hasClass('select2-hidden-accessible')) return;
        if ($sel.hasClass('no-select2')) return;
        if ($sel.closest('.no-select2').length) return;
        
        // Init Select2 dengan dropdownParent ke modal ini
        try {
          $sel.select2({
            width: '100%',
            dropdownParent: $modal
          });
        } catch(e) {
          // Ignore jika Select2 belum ready
        }
      });
    });
  }

  // Selectric
  if(jQuery().selectric) {
    $(".selectric").selectric({
      disableOnMobile: false,
      nativeOnMobile: false
    });
  }

  $(".notification-toggle").dropdown();
  $(".notification-toggle").parent().on('shown.bs.dropdown', function() {
    $(this).find(".navbar-notifikasi-scroll").each(function() {
      var $el = $(this);
      try {
        var ns = $el.getNiceScroll && $el.getNiceScroll();
        if (ns && ns.length && typeof ns.remove === 'function') ns.remove();
      } catch (ignore) {}
    });
  });

  if($(".chat-content").length) {
    $(".chat-content").niceScroll({
        cursoropacitymin: .3,
        cursoropacitymax: .8,
    });
    $('.chat-content').getNiceScroll(0).doScrollTop($('.chat-content').height());
  }

  if(jQuery().summernote) {
    $(".summernote").summernote({
       dialogsInBody: true,
      minHeight: 250,
    });
    $(".summernote-simple").summernote({
       dialogsInBody: true,
      minHeight: 150,
      toolbar: [
        ['style', ['bold', 'italic', 'underline', 'clear']],
        ['font', ['strikethrough']],
        ['para', ['paragraph']]
      ]
    });
  }

  if(window.CodeMirror) {
    $(".codeeditor").each(function() {
      let editor = CodeMirror.fromTextArea(this, {
        lineNumbers: true,
        theme: "duotone-dark",
        mode: 'javascript',
        height: 200
      });
      editor.setSize("100%", 200);
    });
  }

  // Follow function
  $('.follow-btn, .following-btn').each(function() {
    var me = $(this),
        follow_text = 'Follow',
        unfollow_text = 'Following';

    me.click(function() {
      if(me.hasClass('following-btn')) {
        me.removeClass('btn-danger');
        me.removeClass('following-btn');
        me.addClass('btn-primary');
        me.html(follow_text);

        eval(me.data('unfollow-action'));
      }else{
        me.removeClass('btn-primary');
        me.addClass('btn-danger');
        me.addClass('following-btn');
        me.html(unfollow_text);

        eval(me.data('follow-action'));
      }
      return false;
    });
  });

  // Dismiss function
  $("[data-dismiss]").each(function() {
    var me = $(this),
        target = me.data('dismiss');

    me.click(function() {
      $(target).fadeOut(function() {
        $(target).remove();
      });
      return false;
    });
  });

  // Collapsable
  $("[data-collapse]").each(function() {
    var me = $(this),
        target = me.data('collapse');

    me.click(function() {
      $(target).collapse('toggle');
      $(target).on('shown.bs.collapse', function(e) {
        e.stopPropagation();
        me.html('<i class="fas fa-minus"></i>');
      });
      $(target).on('hidden.bs.collapse', function(e) {
        e.stopPropagation();
        me.html('<i class="fas fa-plus"></i>');
      });
      return false;
    });
  });

  // Gallery
  $(".gallery .gallery-item").each(function() {
    var me = $(this);

    me.attr('href', me.data('image'));
    me.attr('title', me.data('title'));
    if(me.parent().hasClass('gallery-fw')) {
      me.css({
        height: me.parent().data('item-height'),
      });
      me.find('div').css({
        lineHeight: me.parent().data('item-height') + 'px'
      });
    }
    me.css({
      backgroundImage: 'url("'+ me.data('image') +'")'
    });
  });
  if(jQuery().Chocolat) {
    $(".gallery").Chocolat({
      className: 'gallery',
      imageSelector: '.gallery-item',
    });
  }

  // Background
  $("[data-background]").each(function() {
    var me = $(this);
    me.css({
      backgroundImage: 'url(' + me.data('background') + ')'
    });
  });

  // Custom Tab
  $("[data-tab]").each(function() {
    var me = $(this);

    me.click(function() {
      if(!me.hasClass('active')) {
        var tab_group = $('[data-tab-group="' + me.data('tab') + '"]'),
            tab_group_active = $('[data-tab-group="' + me.data('tab') + '"].active'),
            target = $(me.attr('href')),
            links = $('[data-tab="'+me.data('tab') +'"]');

        links.removeClass('active');
        me.addClass('active');
        target.addClass('active');
        tab_group_active.removeClass('active');
      }
      return false;
    });
  });

  // Bootstrap 4 Validation
  $(".needs-validation").submit(function() {
    var form = $(this);
    if (form[0].checkValidity() === false) {
      event.preventDefault();
      event.stopPropagation();
    }
    form.addClass('was-validated');
  });

  // alert dismissible
  $(".alert-dismissible").each(function() {
    var me = $(this);

    me.find('.close').click(function() {
      me.alert('close');
    });
  });

  if($('.main-navbar').length) {
  }

  // Image cropper
  $('[data-crop-image]').each(function(e) {
    $(this).css({
      overflow: 'hidden',
      position: 'relative',
      height: $(this).data('crop-image')
    });
  });

  // Slide Toggle
  $('[data-toggle-slide]').click(function() {
    let target = $(this).data('toggle-slide');

    $(target).slideToggle();
    return false;
  });

  // Dismiss modal
  $("[data-dismiss=modal]").click(function() {
    $(this).closest('.modal').modal('hide');

    return false;
  });

  // Width attribute
  $('[data-width]').each(function() {
    $(this).css({
      width: $(this).data('width')
    });
  });

  // Height attribute
  $('[data-height]').each(function() {
    $(this).css({
      height: $(this).data('height')
    });
  });

  // Chocolat
  if($('.chocolat-parent').length && jQuery().Chocolat) {
    $('.chocolat-parent').Chocolat();
  }

  // Sortable card
  if($('.sortable-card').length && jQuery().sortable) {
    $('.sortable-card').sortable({
      handle: '.card-header',
      opacity: .8,
      tolerance: 'pointer'
    });
  }

  // Daterangepicker
  if(jQuery().daterangepicker) {
    if($(".datepicker").length) {
      $('.datepicker').daterangepicker({
        locale: {format: 'YYYY-MM-DD'},
        singleDatePicker: true,
      });
    }
    if($(".datetimepicker").length) {
      $('.datetimepicker').daterangepicker({
        locale: {format: 'YYYY-MM-DD HH:mm'},
        singleDatePicker: true,
        timePicker: true,
        timePicker24Hour: true,
      });
    }
    if($(".daterange").length) {
      $('.daterange').daterangepicker({
        locale: {format: 'YYYY-MM-DD'},
        drops: 'down',
        opens: 'right'
      });
    }
  }

  // Timepicker
  if(jQuery().timepicker && $(".timepicker").length) {
    $(".timepicker").timepicker({
      icons: {
        up: 'fas fa-chevron-up',
        down: 'fas fa-chevron-down'
      }
    });
  }
});
