<?php
//
// ZoneMinder web logging in view file
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//

ModernLayout::start(translate('LoggingIn'));
?>
  <div class="container d-flex justify-content-center align-items-center py-5">
    <div class="card shadow-sm w-100 zm-auth-card">
      <div class="card-body p-4 text-center">
        <h1 class="h4 mb-3 d-flex align-items-center justify-content-center gap-2">
          <i class="material-icons md-24">account_circle</i>
          <span><?php echo validHtmlStr(ZM_WEB_TITLE) . ' ' . translate('Login') ?></span>
        </h1>
        <div class="d-flex align-items-center justify-content-center gap-2 text-body-secondary">
          <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
          <span><?php echo translate('LoggingIn') ?></span>
        </div>
      </div>
    </div>
  </div>
<?php ModernLayout::end(); ?>
