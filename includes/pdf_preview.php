<?php
/** The preview window for document PDFs. Buttons open it with data-nx-pdf="actions/document_pdf.php?..." (see assets/js/actions.js). */
?>
<style nonce="<?= nxCspNonce() ?>">
    .nx-pdf-modal { position: fixed; inset: 0; z-index: 90; background: rgba(2, 6, 23, .7); display: flex; align-items: center; justify-content: center; padding: 12px; }
    .nx-pdf-modal[hidden] { display: none; }
    .nx-pdf-box { background: #fff; border-radius: 16px; width: 100%; max-width: 920px; height: 92vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 20px 50px rgba(0,0,0,.35); }
    .nx-pdf-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 16px; border-bottom: 1px solid #e2e8f0; flex: none; }
    .nx-pdf-bar h3 { margin: 0; font-size: 14px; font-weight: 600; color: #0f172a; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .nx-pdf-actions { display: flex; align-items: center; gap: 8px; flex: none; }
    .nx-pdf-btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 12px; border-radius: 8px; border: 1px solid #cbd5e1; background: #f8fafc; color: #1e293b; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; }
    .nx-pdf-btn:hover { background: #e2e8f0; }
    .nx-pdf-btn:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
    .nx-pdf-frame { flex: 1; width: 100%; border: 0; background: #e2e8f0; }
</style>
<div id="nx-pdf-modal" class="nx-pdf-modal" hidden data-nx-pdf-close>
    <div class="nx-pdf-box" role="dialog" aria-modal="true" aria-labelledby="nx-pdf-title">
        <div class="nx-pdf-bar">
            <h3 id="nx-pdf-title">Document preview</h3>
            <div class="nx-pdf-actions">
                <a id="nx-pdf-download" class="nx-pdf-btn" href="#">Download PDF</a>
                <button type="button" class="nx-pdf-btn" data-nx-pdf-close>Close</button>
            </div>
        </div>
        <iframe id="nx-pdf-frame" class="nx-pdf-frame" src="about:blank" title="Document preview"></iframe>
    </div>
</div>
