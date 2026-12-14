function togglePassword() {
    const passwordField = document.getElementById('Password');
    const eyeIcon = document.getElementById('eye-icon');
    if (!passwordField || !eyeIcon) return;

    if (passwordField.type === 'password') {
        passwordField.type = 'text';
        // Change to "eye-off" icon
        eyeIcon.innerHTML = `
            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
            <line x1="1" y1="1" x2="23" y2="23"></line>
        `;
    } else {
        passwordField.type = 'password';
        // Change back to "eye" icon
        eyeIcon.innerHTML = `
            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
            <circle cx="12" cy="12" r="3"></circle>
        `;
    }
}

// Toggle Sidebar for Mobile
function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    if (sidebar) sidebar.classList.toggle('active');
}

// Close sidebar when clicking outside on mobile
document.addEventListener('click', function (event) {
    const sidebar = document.getElementById('sidebar');
    const menuToggle = document.querySelector('.menu-toggle');

    if (window.innerWidth <= 768) {
        if (sidebar && !sidebar.contains(event.target) && (!menuToggle || !menuToggle.contains(event.target))) {
            sidebar.classList.remove('active');
        }
    }
});

function updateDateTime() {
    const dateTimeElement = document.getElementById('dateTime');
    if (!dateTimeElement) return; // exit if element not found

    const options = {
        weekday: 'short',
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
    };

    const now = new Date();
    const formattedDate = now.toLocaleDateString('en-US', options);

    dateTimeElement.textContent = formattedDate;
}

// Update time every minute
updateDateTime();
setInterval(updateDateTime, 60000);


// Highlight active nav item based on current page
document.addEventListener('DOMContentLoaded', function () {
    const currentPage = window.location.pathname.split('/').pop();
    const navItems = document.querySelectorAll('.nav-item');

    navItems.forEach(item => {
        const href = item.getAttribute('href');
        if (href === currentPage) {
            item.classList.add('active');
        }
    });
});

// Smooth scroll for anchor links
document.querySelectorAll('a[href^="#"]').forEach(anchor => {
    anchor.addEventListener('click', function (e) {
        const href = this.getAttribute('href');
        // Skip bare '#' anchors (used for buttons/modals) to avoid SyntaxError
        if (!href || href === '#') return;
        e.preventDefault();
        try {
            const target = document.querySelector(href);
            if (target) {
                target.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
            }
        } catch (err) {
            // Invalid selector, skip
        }
    });
});

// Add loading animation
window.addEventListener('load', function () {
    document.body.classList.add('loaded');
});

// Confirm logout
const logoutLink = document.querySelector('.nav-item.logout');
if (logoutLink) {
    logoutLink.addEventListener('click', function (e) {
        if (!confirm('Are you sure you want to logout?')) {
            e.preventDefault();
        }
    });
}

function handleEditBtnClick(btn) {
    if (!btn) return;
    const variantId = btn.getAttribute('data-variant-id');
    const sku = btn.getAttribute('data-sku');
    const stock = btn.getAttribute('data-stock');
    const name = btn.getAttribute('data-name');
    adjustStock(variantId, sku, stock, name);
}

function handleHistoryBtnClick(btn) {
    if (!btn) return;
    const variantId = btn.getAttribute('data-variant-id');
    const sku = btn.getAttribute('data-sku');
    viewHistory(variantId, sku);
}

function updateEditSupplierStockOptions(supplierBreakdown) {
    const supplierSelect = document.getElementById('edit_supplier_id');
    const damagedSupplierSelect = document.getElementById('damaged_supplier_id');
    const infoBox = document.getElementById('edit_supplier_info_box');
    const supplierList = document.getElementById('edit_supplier_variants_list');
    const summaryBadge = document.getElementById('edit_sup_summary_badge');
    const breakdown = Array.isArray(supplierBreakdown) ? supplierBreakdown : [];

    const stockBySupplier = new Map();
    breakdown.forEach(stock => {
        stockBySupplier.set(String(stock.Supplier_ID), parseInt(stock.available_qty, 10) || 0);
    });

    if (supplierSelect) {
        Array.from(supplierSelect.options).forEach(option => {
            if (!option.value || option.value === 'ADD_NEW') return;
            if (!option.dataset.supplierName) option.dataset.supplierName = option.textContent.trim();
            const quantity = stockBySupplier.get(String(option.value));
            option.textContent = quantity === undefined
                ? option.dataset.supplierName
                : `${option.dataset.supplierName} — ${quantity} ${quantity === 1 ? 'stock' : 'stocks'}`;
        });
    }

    if (supplierList) {
        supplierList.replaceChildren();
        breakdown.forEach(stock => {
            const row = document.createElement('div');
            const quantity = parseInt(stock.available_qty, 10) || 0;
            row.textContent = `${stock.Supplier_Name} — ${quantity} ${quantity === 1 ? 'stock' : 'stocks'}`;
            supplierList.appendChild(row);
        });
    }
    if (summaryBadge) {
        summaryBadge.textContent = `${breakdown.length} supplier${breakdown.length === 1 ? '' : 's'}`;
    }
    if (infoBox) infoBox.style.display = breakdown.length ? 'block' : 'none';

    if (damagedSupplierSelect) {
        damagedSupplierSelect.innerHTML = '<option value="">-- Select Supplier --</option>';
        breakdown.forEach(stock => {
            const quantity = parseInt(stock.available_qty, 10) || 0;
            const option = document.createElement('option');
            option.value = stock.Supplier_ID;
            option.textContent = `${stock.Supplier_Name} — ${quantity} ${quantity === 1 ? 'stock' : 'stocks'}`;
            damagedSupplierSelect.appendChild(option);
        });
        damagedSupplierSelect.value = '';
    }
}

function openInventoryHealthDetails(buttonEl) {
    if (!buttonEl) return;

    let data;
    try {
        data = JSON.parse(buttonEl.getAttribute('data-inventory-movement') || '{}');
    } catch (error) {
        console.error('Unable to parse inventory health details:', error);
        return;
    }

    if (typeof window.viewProductMovements === 'function') {
        window.viewProductMovements(data);
        return;
    }

    const modal = document.getElementById('inventoryMovementModal');
    const body = document.getElementById('invMoveModalBody');
    if (!modal || !body) {
        console.error('Inventory health details modal elements are missing.');
        return;
    }

    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[character]));
    const movements = Array.isArray(data.movements) ? data.movements : [];
    const movementRows = movements.map(movement => `
        <tr>
            <td>${escapeHtml(movement.Entry_Date || 'N/A')}</td>
            <td>${escapeHtml(movement.Activity_Type || 'N/A')}</td>
            <td>${escapeHtml(movement.Reference_Number || 'N/A')}</td>
            <td>${escapeHtml(movement.Quantity ?? 0)}</td>
            <td>${escapeHtml(movement.Processed_By || 'System')}</td>
        </tr>
    `).join('');

    document.getElementById('invMoveModalTitle').textContent = `${data.brand ? data.brand + ' - ' : ''}${data.product_name || 'Product Details'}`;
    document.getElementById('invMoveModalSubtitle').textContent = `SKU: ${data.sku || 'N/A'} | Size: ${data.size || 'N/A'} | Color: ${data.color || 'N/A'}`;
    body.innerHTML = `
        <p>Current Stock: <strong>${escapeHtml(data.current_stock ?? 0)}</strong> | Units Sold: <strong>${escapeHtml(data.units_sold ?? 0)}</strong> | Health: <strong>${escapeHtml(data.health_status || 'Healthy')}</strong></p>
        <div style="overflow-x:auto;">
            <table class="report-table" style="width:100%;">
                <thead><tr><th>Date</th><th>Activity</th><th>Reference</th><th>Quantity</th><th>Processed By</th></tr></thead>
                <tbody>${movementRows || '<tr><td colspan="5">No stock movement records found.</td></tr>'}</tbody>
            </table>
        </div>
    `;
    modal.style.display = 'block';
}

window.openInventoryHealthDetails = openInventoryHealthDetails;

document.addEventListener('click', function (event) {
    const button = event.target.closest('.inventory-health-view-btn');
    if (!button) return;

    event.preventDefault();
    openInventoryHealthDetails(button);
});

function handleCustomerReportAction(button) {
    if (!button) return;

    const customerId = button.getAttribute('data-customer-id');
    const customerName = button.getAttribute('data-customer-name') || 'Unnamed';
    const isHistory = button.classList.contains('view-order-history-btn');
    const existingHandler = isHistory ? window.viewCustomerOrderHistory : window.viewCustomerReviews;

    if (customerId && typeof existingHandler === 'function') {
        existingHandler(customerId, customerName);
        return;
    }

    const modalId = isHistory ? 'customerHistoryModal' : 'customerReviewsModal';
    const titleId = isHistory ? 'custHistoryTitle' : 'custReviewsTitle';
    const contentId = isHistory ? 'custHistoryContent' : 'custReviewsContent';
    const action = isHistory ? 'get_customer_orders' : 'get_customer_reviews';
    const modal = document.getElementById(modalId);
    const title = document.getElementById(titleId);
    const content = document.getElementById(contentId);
    if (!customerId || !modal || !content) {
        console.error('Customer report action elements are missing.', { customerId, modal: !!modal, content: !!content });
        return;
    }

    if (title) title.textContent = isHistory ? `${customerName}'s Order History` : `${customerName}'s Customer Reviews`;
    content.textContent = 'Loading...';
    modal.style.display = 'block';

    fetch(`${window.location.pathname}?${action}=${encodeURIComponent(customerId)}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' }
    })
        .then(response => response.json())
        .then(rows => {
            if (!Array.isArray(rows) || rows.length === 0) {
                content.textContent = isHistory ? 'No orders found for this customer.' : 'No reviews found for this customer.';
                return;
            }

            content.innerHTML = isHistory
                ? `<table class="report-table"><thead><tr><th>Date</th><th>Transaction</th><th>Payment</th><th>Status</th><th>Total</th></tr></thead><tbody>${rows.map(row => `<tr><td>${row.Sale_Date || 'N/A'}</td><td>${row.Transaction_Number || 'N/A'}</td><td>${row.Payment_Method || 'N/A'}</td><td>${row.Status || 'Unknown'}</td><td>${row.Total !== undefined ? parseFloat(row.Total).toLocaleString() : '0.00'}</td></tr>`).join('')}</tbody></table>`
                : `<table class="report-table"><thead><tr><th>Date</th><th>Product</th><th>Rating</th><th>Comment</th></tr></thead><tbody>${rows.map(row => `<tr><td>${row.Created_At || 'N/A'}</td><td>${row.Brand ? row.Brand + ' - ' : ''}${row.Product_Name || 'N/A'}</td><td>${row.Rating || 'N/A'}</td><td>${row.Comment || 'No comment'}</td></tr>`).join('')}</tbody></table>`;
        })
        .catch(error => {
            console.error('Customer report action failed:', error);
            content.textContent = 'Unable to load customer details.';
        });
}

document.addEventListener('click', function (event) {
    const button = event.target.closest('.view-order-history-btn, .view-customer-reviews-btn');
    if (!button) return;

    event.preventDefault();
    event.stopPropagation();
    handleCustomerReportAction(button);
});

function addAdditionalImageUrlInput() {
    const container = document.getElementById('additional_urls_container');
    if (!container) return;

    const wrapper = document.createElement('div');
    wrapper.className = 'additional-url-row';
    wrapper.style.cssText = 'display:flex; gap:8px; align-items:center;';
    wrapper.innerHTML = `
        <input type="file" name="variant_images[]" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp" style="flex:1;">
        <button type="button" class="btn btn-sm" onclick="this.parentElement.remove()" style="background:rgba(231,76,60,0.2); color:#e74c3c; border:1px solid rgba(231,76,60,0.4); padding:6px 10px; border-radius:6px; cursor:pointer;" title="Remove link">
            <i class="fas fa-trash-alt"></i>
        </button>
    `;
    container.appendChild(wrapper);
}

function deleteVariantImageAJAX(imageId, btn) {
    if (!confirm('Are you sure you want to remove this image from the gallery?')) return;

    fetch(`inventory.php?action=delete_variant_image&image_id=${imageId}`)
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                const item = btn.closest('.existing-gallery-item');
                if (item) item.remove();

                const container = document.getElementById('existing_gallery_container');
                const wrapper = document.getElementById('existing_gallery_wrapper');
                if (container && container.children.length === 0 && wrapper) {
                    wrapper.style.display = 'none';
                }
            } else {
                alert(data.error || 'Failed to delete image.');
            }
        })
        .catch(err => console.error("Error deleting variant image:", err));
}

function adjustStock(variantId, sku, currentStock, productName) {
    // Open modal immediately so the user gets instant visual feedback
    openAdjustModal();

    const setVal = (id, val) => { const el = document.getElementById(id); if (el) el.value = val; };
    const setSrc = (id, val) => { const el = document.getElementById(id); if (el) el.src = val; };

    setVal('variant_id', variantId);
    setVal('edit_product_name', productName || '');
    setVal('edit_category_id', '');
    setVal('edit_size_id', '');
    setVal('edit_color_id', '');
    setVal('edit_supplier_id', '');
    setVal('damaged_supplier_id', '');
    updateEditSupplierStockOptions([]);
    setVal('sku_display', sku);
    setVal('barcode_display', '');
    setVal('current_stock', currentStock);
    setVal('damaged_current_stock', currentStock);
    setVal('quantity', '');
    setVal('edit_product_image_file', '');
    setVal('edit_variant_image_file', '');

    // Reset and hide any expanded "+ Add New" fields
    ['edit_new_category_input', 'edit_new_size_input', 'edit_new_color_input', 'edit_new_supplier_group'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.style.display = 'none';
            const inputs = el.querySelectorAll ? el.querySelectorAll('input') : [el];
            inputs.forEach(inp => { if (inp && inp.value !== undefined) inp.value = ''; });
        }
    });

    setSrc('adj_product_image', 'https://via.placeholder.com/120?text=Load...');
    setSrc('adj_variant_image', 'https://via.placeholder.com/250?text=Load...');

    const urlsContainer = document.getElementById('additional_urls_container');
    if (urlsContainer) {
        urlsContainer.innerHTML = '';
        addAdditionalImageUrlInput(); // Add 1 initial empty input
    }

    const galleryContainer = document.getElementById('existing_gallery_container');
    const galleryWrapper = document.getElementById('existing_gallery_wrapper');
    if (galleryContainer && galleryWrapper) {
        galleryContainer.innerHTML = '';
        galleryWrapper.style.display = 'none';
    }

    fetch(`inventory.php?action=get_variant_full_info&variant_id=${variantId}`)
        .then(res => res.json())
        .then(data => {
            if (data && !data.error) {
                setVal('edit_product_name', data.Product_Name || productName || '');
                setVal('edit_category_id', data.Category_ID || '');
                if (typeof window.onEditCategoryChange === 'function') {
                    window.onEditCategoryChange(data.Category_ID || '', data.Size_ID || '');
                } else {
                    setVal('edit_size_id', data.Size_ID || '');
                }
                ['edit_category_id', 'edit_size_id', 'edit_color_id'].forEach(id => {
                    const field = document.getElementById(id);
                    if (field) field.disabled = true;
                });
                const productNameField = document.getElementById('edit_product_name');
                if (productNameField) productNameField.readOnly = true;
                setVal('edit_color_id', data.Color_ID || '');
                setVal('edit_supplier_id', data.Supplier_ID || '');
                setVal('sku_display', data.SKU || sku);
                setVal('barcode_display', data.Barcode || '');

                if (data.current_stock !== undefined) {
                    setVal('current_stock', data.current_stock);
                    setVal('damaged_current_stock', data.current_stock);
                }

                updateEditSupplierStockOptions(data.supplier_breakdown);

                const pImage = data.Product_Image || '';
                const vImage = data.Variant_Image || '';

                setSrc('adj_product_image', pImage ? pImage : 'https://via.placeholder.com/120?text=No+Img');
                setSrc('adj_variant_image', vImage ? vImage : 'https://via.placeholder.com/250?text=No+Img');

                // Load existing gallery images if available
                if (galleryContainer && galleryWrapper && data.additional_images && data.additional_images.length > 0) {
                    galleryWrapper.style.display = 'block';
                    galleryContainer.innerHTML = '';
                    data.additional_images.forEach(img => {
                        const div = document.createElement('div');
                        div.className = 'existing-gallery-item';
                        div.style.cssText = 'position:relative; width:80px; height:80px; border-radius:6px; overflow:hidden; border:1px solid #444; background:#111;';
                        div.innerHTML = `
                            <img src="${img.Image_Path}" style="width:100%; height:100%; object-fit:cover;" alt="Gallery Image" onerror="this.onerror=null;this.src='https://via.placeholder.com/80?text=No+Img';">
                            <button type="button" onclick="deleteVariantImageAJAX(${img.Image_ID}, this)" style="position:absolute; top:3px; right:3px; background:rgba(231,76,60,0.9); color:#fff; border:none; border-radius:50%; width:20px; height:20px; font-size:10px; cursor:pointer; display:flex; align-items:center; justify-content:center;" title="Delete image">&times;</button>
                        `;
                        galleryContainer.appendChild(div);
                    });
                }
            }
        })
        .catch(err => console.error("Error loading variant data:", err));

    try {
        const fileInput = document.getElementById('variant_images');
        if (fileInput) fileInput.value = '';
    } catch (e) {
        console.warn("Could not reset file input value:", e);
    }
}

function openAdjustModal() {
    let modal = document.getElementById('adjustModal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'adjustModal';
        modal.className = 'modal';
        modal.style.cssText = 'display:block; position:fixed; z-index:999999; left:0; top:0; width:100%; height:100%; overflow:auto; background:rgba(0,0,0,0.7); visibility:visible; opacity:1;';
        modal.innerHTML = `
            <div class="modal-content" style="background:var(--bg-card,#1e1e2e); color:var(--text-primary,#fff); margin:3% auto; padding:24px 28px; width:90%; max-width:850px; border-radius:12px; border:1px solid var(--border-color,#333); box-shadow:0 8px 40px rgba(0,0,0,0.5); position:relative;">
                <div class="modal-header" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid var(--border-color,#333); padding-bottom:10px;">
                    <h2 style="margin:0; font-size:1.3em; color:var(--text-primary,#fff);"><i class="fas fa-edit" style="margin-right:10px; color:#f39c12;"></i>Edit Stock & Information</h2>
                    <span class="close" onclick="closeAdjustModal()" style="font-size:24px; cursor:pointer; color:#aaa;">&times;</span>
                </div>
                <form id="adjustForm" method="POST" action="adjust_stock.php" enctype="multipart/form-data">
                    <input type="hidden" name="variant_id" id="variant_id">
                    <div style="display:flex; gap:25px; align-items:stretch; flex-wrap:wrap;">
                        <div style="flex:0 0 250px; display:flex; flex-direction:column; gap:20px; border-right:1px solid #333; padding-right:20px;">
                            <div>
                                <strong style="color:var(--text-secondary); font-size:0.85em; display:block; margin-bottom:8px;">Product Image</strong>
                                <img id="adj_product_image" src="" style="width:120px; height:120px; object-fit:cover; border-radius:8px; border:1px solid #333; background:rgba(255,255,255,0.05);" alt="No Image">
                            </div>
                            <div>
                                <strong style="color:var(--text-secondary); font-size:0.85em; display:block; margin-bottom:8px;">Variant Image</strong>
                                <img id="adj_variant_image" src="" style="width:100%; aspect-ratio:1; object-fit:cover; border-radius:8px; border:1px solid #333; background:rgba(255,255,255,0.05);" alt="No Image">
                            </div>
                        </div>
                        <div style="flex:1; min-width:300px;">
                            <h4 style="margin-top:0; margin-bottom:12px; font-size:1.05em; color:var(--text-primary); border-bottom:1px solid #333; padding-bottom:8px;">Variant Information</h4>
                            <div style="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-bottom:15px;">
                                <div class="form-group"><label>Product Name</label><input type="text" name="edit_product_name" id="edit_product_name" class="form-control"></div>
                                <div class="form-group"><label>Size</label><input type="text" id="edit_size" class="form-control"></div>
                                <div class="form-group"><label>Color</label><input type="text" id="edit_color" class="form-control"></div>
                                <div class="form-group"><label>Supplier</label><input type="text" id="edit_supplier" class="form-control" readonly style="background:rgba(0,0,0,0.2);"></div>
                                <div class="form-group"><label>SKU</label><input type="text" name="edit_sku" id="sku_display" class="form-control" readonly></div>
                                <div class="form-group"><label>Barcode</label><input type="text" name="edit_barcode" id="barcode_display" class="form-control" readonly></div>
                                <div class="form-group" style="grid-column:span 2;"><label>Main Product Image Link <small>(URL)</small></label><input type="url" name="edit_product_image_url" id="edit_product_image_url" class="form-control" placeholder="https://example.com/main.jpg"></div>
                                <div class="form-group" style="grid-column:span 2;"><label>Main Variant Image Link <small>(URL)</small></label><input type="url" name="edit_variant_image_url" id="edit_variant_image_url" class="form-control" placeholder="https://example.com/variant.jpg"></div>

                                <!-- Additional Image URLs Gallery Container -->
                                <div class="form-group" style="grid-column: span 2; background: rgba(255,255,255,0.03); padding: 14px; border-radius: 8px; border: 1px dashed rgba(255,255,255,0.15);">
                                    <label style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; font-weight:700; color:var(--text-primary);">
                                        <span><i class="fas fa-images" style="color:#3498db; margin-right:6px;"></i> Additional Product Image URLs <small style="color:var(--text-secondary); font-weight:normal;">(For Gallery Slideshow)</small></span>
                                        <button type="button" class="btn btn-sm" onclick="addAdditionalImageUrlInput()" style="background:rgba(52,152,219,0.2); color:#3498db; border:1px solid rgba(52,152,219,0.4); font-size:0.8rem; padding:4px 10px; border-radius:6px; cursor:pointer;">
                                            <i class="fas fa-plus-circle"></i> Add Image URL
                                        </button>
                                    </label>
                                    <div id="additional_urls_container" style="display:flex; flex-direction:column; gap:10px;"></div>
                                </div>

                                <!-- Existing Gallery Images Preview -->
                                <div class="form-group" id="existing_gallery_wrapper" style="grid-column: span 2; display:none;">
                                    <label style="font-weight:700; color:var(--text-primary); margin-bottom:8px; display:block;">
                                        <i class="fas fa-photo-video" style="color:#9b59b6; margin-right:6px;"></i> Existing Gallery Images
                                    </label>
                                    <div id="existing_gallery_container" style="display:flex; flex-wrap:wrap; gap:10px; background:rgba(0,0,0,0.2); padding:10px; border-radius:8px; border:1px solid #333;"></div>
                                </div>

                                <button type="submit" class="btn btn-primary" style="padding:10px 24px; font-size:1rem; font-weight:600; border-radius:8px; color:#fff; background:linear-gradient(135deg,#6FAF8A,#5E9B78);">Save Updates</button>
                            </div>
                            <h4 style="margin-top:25px; margin-bottom:12px; font-size:1.05em; color:#e67e22; border-bottom:1px solid rgba(230,126,34,0.3); padding-bottom:8px;">Stock Adjustment <small style="color:var(--text-secondary); font-weight:normal;">(For Damaged Items)</small></h4>
                            <div style="display:flex; gap:15px;">
                                <div class="form-group" style="flex:1;"><label>Current Stock</label><input type="text" id="current_stock" class="form-control" readonly style="background:rgba(0,0,0,0.2);"></div>
                                <div class="form-group" style="flex:1;"><label>Damaged Quantity</label><input type="number" name="quantity" id="quantity" min="0" class="form-control" placeholder="0"></div>
                            </div>
                            <div class="form-group"><label>Reason / Notes</label><input type="text" name="notes" placeholder="e.g. torn sole, water damage, stitching defect" class="form-control"></div>
                            <input type="hidden" name="adjustment_type" id="adjustment_type" value="remove">
                            <input type="hidden" name="action_type" value="save_all">
                            <hr style="border-top:1px solid #333; margin:20px 0;">
                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                <button type="button" class="btn" id="damagedBtn" style="background:linear-gradient(135deg,#e67e22,#d35400); color:#fff; border:none; padding:10px 16px; border-radius:8px; font-size:0.95rem; font-weight:600; cursor:pointer;" onclick="markAsDamaged()"><i class="fas fa-exclamation-triangle"></i> Deduct Damaged Stock</button>
                                <input type="file" name="variant_images[]" id="variant_images" style="display:none;" multiple onchange="uploadVariantImagesAJAX()">
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        `;
        document.body.appendChild(modal);
    } else {
        modal.style.display = 'block';
        modal.style.visibility = 'visible';
        modal.style.opacity = '1';
        modal.style.zIndex = '999999';
    }
    document.body.style.overflow = 'hidden';
}

function closeAdjustModal() {
    const modal = document.getElementById('adjustModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';
        const form = document.getElementById('adjustForm');
        if (form) form.reset();
    }
}

function viewHistory(variantId, sku) {
    let modal = document.getElementById('historyModal');
    let content = document.getElementById('historyContent');

    if (!modal || !content) {
        let existingModal = document.getElementById('historyModal');
        if (!existingModal) {
            existingModal = document.createElement('div');
            existingModal.id = 'historyModal';
            existingModal.className = 'modal';
            existingModal.style.cssText = 'display:none; position:fixed; z-index:10000; left:0; top:0; width:100%; height:100%; overflow:auto; background:rgba(0,0,0,0.7);';
            existingModal.innerHTML = `
                <div class="modal-content" style="background:var(--bg-card,#1e1e2e); color:var(--text-primary,#fff); margin:5% auto; padding:24px 28px; width:90%; max-width:860px; border-radius:12px; border:1px solid var(--border-color,#333); box-shadow:0 8px 40px rgba(0,0,0,0.5); position:relative;">
                    <div class="modal-header" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid var(--border-color,#333); padding-bottom:10px;">
                        <h2 style="margin:0; font-size:1.3em; color:var(--text-primary,#fff);"><i class="fas fa-history" style="margin-right:10px; color:#1abc9c;"></i>Stock History</h2>
                        <span onclick="closeHistoryModal()" style="cursor:pointer; font-size:1.8em; line-height:1; opacity:.7; color:var(--text-primary,#fff);">&times;</span>
                    </div>
                    <div id="historyContent" style="max-height:500px; overflow-y:auto;"></div>
                </div>
            `;
            document.body.appendChild(existingModal);
        }
        modal = existingModal;
        content = document.getElementById('historyContent');
    }

    if (!content) return;

    content.innerHTML = '<div style="text-align:center;padding:40px;"><i class="fas fa-spinner fa-spin" style="font-size:2em;color:#1abc9c;"></i><p style="margin-top:15px;color:var(--text-secondary,#aaa);">Loading history...</p></div>';
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';

    fetch(`inventory.php?action=variant_history&variant_id=${encodeURIComponent(variantId)}`)
        .then(res => res.text())
        .then(html => {
            content.innerHTML = `<div style="padding:10px;"><h3 style="margin-bottom:12px;color:var(--text-primary,#fff);">Stock History for ${sku}</h3>` + html + `</div>`;
        })
        .catch(err => {
            console.error('Error loading history:', err);
            content.innerHTML = '<div style="text-align:center;padding:40px;color:#c0392b;">Unable to load history.</div>';
        });
}

function closeHistoryModal() {
    const modal = document.getElementById('historyModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';
    }
}

// Close modals when clicking outside
window.addEventListener('click', function (event) {
    const adjustModal = document.getElementById('adjustModal');
    const historyModal = document.getElementById('historyModal');
    const forgotModal = document.getElementById('forgotModal');
    const changePassModal = document.getElementById('changePassModal');

    if (adjustModal && event.target === adjustModal) {
        closeAdjustModal();
    }
    if (historyModal && event.target === historyModal) {
        closeHistoryModal();
    }
    if (forgotModal && event.target === forgotModal) {
        hideForgotModal();
    }
    if (changePassModal && event.target === changePassModal) {
        hideChangePassModal();
    }
});

// Close modals with ESC key
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        const adjustModal = document.getElementById('adjustModal');
        const historyModal = document.getElementById('historyModal');

        if (adjustModal && adjustModal.style.display === 'block') {
            closeAdjustModal();
        }
        if (historyModal && historyModal.style.display === 'block') {
            closeHistoryModal();
        }
    }
});

// Form validation for inventory adjustment
document.addEventListener('DOMContentLoaded', function () {
    const adjustForm = document.getElementById('adjustForm');

    if (adjustForm) {
        adjustForm.addEventListener('submit', function (e) {
            const quantityField = adjustForm.querySelector('[name="quantity"]');
            const quantityRaw = quantityField ? quantityField.value.trim() : '';
            const quantity = quantityRaw === '' ? 0 : parseInt(quantityRaw, 10);
            const adjustmentTypeInput = adjustForm.querySelector('[name="adjustment_type"]');
            const adjustmentType = adjustmentTypeInput ? adjustmentTypeInput.value : '';
            const currentStock = parseInt(document.getElementById('current_stock').value, 10) || 0;
            const notesField = adjustForm.querySelector('[name="notes"]');
            const notesVal = notesField ? notesField.value.trim() : '';

            // Allow plain "Save Updates" when quantity is blank.
            if (quantityRaw === '') {
                return true;
            }

            // Validate damaged quantity only when the user is actually adjusting stock.
            if (isNaN(quantity) || quantity <= 0) {
                showToast('Please enter a valid quantity greater than 0 for damaged adjustments', 'error');
                e.preventDefault();
                return false;
            }

            if (!notesVal) {
                showToast('Please enter a reason/notes for the damaged adjustment', 'error');
                if (notesField) notesField.focus();
                e.preventDefault();
                return false;
            }

            if (adjustmentTypeInput) adjustmentTypeInput.value = 'remove';

            if (notesField && !/\[DAMAGED PRODUCT\]/i.test(notesField.value)) {
                notesField.value = '[DAMAGED PRODUCT] ' + notesField.value;
            }

            if (adjustmentType === 'remove' && quantity > currentStock) {
                if (!confirm(`Warning: Removing ${quantity} from current stock of ${currentStock} will result in ${currentStock - quantity} stock.\n\nContinue anyway?`)) {
                    e.preventDefault();
                    return false;
                }
            }

            if (quantity > 100) {
                if (!confirm(`You are adjusting stock by ${quantity} units. Is this correct?`)) {
                    e.preventDefault();
                    return false;
                }
            }

            return true;
        });
    }

    // Auto-hide alerts after 5 seconds
    const alerts = document.querySelectorAll('.alert, .alert-auto-hide');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'opacity 0.5s ease';
            alert.style.opacity = '0';
            setTimeout(() => {
                alert.style.visibility = 'hidden';
                if (alert.classList.contains('alert')) alert.remove();
            }, 500);
        }, 5000);
    });

    // Success/Error toast for inventory pages
    const inventoryMessage = document.getElementById('inventoryMessage');
    if (inventoryMessage) {
        const successMsg = inventoryMessage.dataset.success;
        const errorMsg = inventoryMessage.dataset.error;
        if (successMsg) {
            showToast(successMsg, 'success');
        } else if (errorMsg) {
            showToast(errorMsg, 'error');
        }
    }

    // Dynamic Image Previews for Edit Info Modal
    const editProdUrl = document.getElementById('edit_product_image_url');
    const editVarUrl = document.getElementById('edit_variant_image_url');

    if (editProdUrl) {
        editProdUrl.addEventListener('input', function () {
            document.getElementById('adj_product_image').src = this.value ? this.value : 'https://via.placeholder.com/120?text=No+Img';
        });
    }

    if (editVarUrl) {
        editVarUrl.addEventListener('input', function () {
            document.getElementById('adj_variant_image').src = this.value ? this.value : 'https://via.placeholder.com/250?text=No+Img';
        });
    }

});

function showForgotModal() {
    const modal = document.getElementById('forgotModal');
    if (modal) modal.style.display = 'block';
}

function hideForgotModal() {
    const modal = document.getElementById('forgotModal');
    if (modal) modal.style.display = 'none';
}

function showChangePassModal() {
    const modal = document.getElementById('changePassModal');
    if (modal) modal.style.display = 'block';
}

function hideChangePassModal() {
    const modal = document.getElementById('changePassModal');
    if (modal) modal.style.display = 'none';
}

/**
 * Validates password length (min 6 chars) before submission
 * @param {string} formId - The ID of the form to validate
 * @param {string} errorContainerId - The ID of the div to show errors in
 * @returns {boolean}
 */
function validatePasswordUpdate(formId, errorContainerId) {
    const form = document.getElementById(formId);
    const errorDiv = document.getElementById(errorContainerId);
    if (!form) return true;

    const newPass = form.querySelector('input[name="NewPassword"]') || form.querySelector('input[name="new_password"]');
    const confirmPass = form.querySelector('input[name="ConfirmPassword"]') || form.querySelector('input[name="confirm_password"]');

    if (newPass && newPass.value.length < 6) {
        showLocalError(errorDiv, "Password must be at least 6 characters long.");
        return false;
    }

    if (newPass && confirmPass && newPass.value !== confirmPass.value) {
        showLocalError(errorDiv, "Passwords do not match.");
        return false;
    }

    return true;
}

function showLocalError(container, message) {
    if (!container) {
        alert(message);
        return;
    }
    container.innerHTML = `<i class="fas fa-exclamation-circle" style="margin-right: 8px;"></i> ${message}`;
    container.style.display = 'block';
    // Auto hide local error after 5s
    setTimeout(() => {
        container.style.opacity = '0';
        setTimeout(() => {
            container.style.display = 'none';
            container.style.opacity = '1';
        }, 500);
    }, 5000);
}
// ========================================
// PRODUCTS PAGE - MODAL FUNCTIONS
// ========================================

function openAddModal() {
    const modal = document.getElementById('addModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
}

function closeAddModal() {
    const modal = document.getElementById('addModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';
        const form = document.getElementById('addForm');
        if (form) form.reset();

        // Reset profit display
        const profitDisplay = document.getElementById('profit_display');
        if (profitDisplay) profitDisplay.style.display = 'none';
    }
}

function openEditModal() {
    const modal = document.getElementById('editModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
}

function closeEditModal() {
    const modal = document.getElementById('editModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';
        const form = document.getElementById('editForm');
        if (form) form.reset();
    }
}

function openVariantsModal() {
    const modal = document.getElementById('variantsModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
}

function closeVariantsModal() {
    const modal = document.getElementById('variantsModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';
        const content = document.getElementById('variantsContent');
        if (content) content.innerHTML = '';
    }
}

// ========================================
// VARIANT MANAGEMENT
// ========================================

function addVariant() {
    const variantsList = document.getElementById('variantsList');
    if (!variantsList) return;

    const firstVariant = variantsList.querySelector('.variant-item');
    const newVariant = firstVariant.cloneNode(true);

    // Reset all select values
    newVariant.querySelectorAll('select').forEach(select => {
        select.selectedIndex = 0;
    });

    // Reset all inputs
    newVariant.querySelectorAll('input').forEach(input => {
        if (input.type === 'number') {
            input.value = '1';
        } else {
            input.value = '';
        }
    });

    // Hide new_size_wrap and new_color input
    const sizeWrap = newVariant.querySelector('.new_size_wrap');
    if (sizeWrap) {
        sizeWrap.style.display = 'none';
        const sizeInp = sizeWrap.querySelector('input[name="new_sizes[]"]');
        if (sizeInp) sizeInp.required = false;
    }

    const colorInp = newVariant.querySelector('input[name="new_colors[]"]');
    if (colorInp) {
        colorInp.style.display = 'none';
        colorInp.required = false;
    }

    variantsList.appendChild(newVariant);
}

function removeVariant(button) {
    const variantsList = document.getElementById('variantsList');
    if (!variantsList) return;

    const variants = variantsList.querySelectorAll('.variant-item');

    // Keep at least one variant form
    if (variants.length > 1) {
        button.closest('.variant-item').remove();
    } else {
        showToast('At least one variant is required. Please keep at least one size and color option.', 'warning');
    }
}

// ========================================
// CUSTOM TOAST NOTIFICATION (replaces alert())
// ========================================
function showToast(message, type = 'info') {
    // Remove existing toast if any
    const existing = document.getElementById('customToast');
    if (existing) existing.remove();

    const icons = {
        warning: 'fas fa-exclamation-triangle',
        error: 'fas fa-times-circle',
        success: 'fas fa-check-circle',
        info: 'fas fa-info-circle'
    };
    const colors = {
        warning: { bg: '#fff3cd', border: '#f39c12', text: '#856404', icon: '#f39c12' },
        error: { bg: '#f8d7da', border: '#e74c3c', text: '#721c24', icon: '#e74c3c' },
        success: { bg: '#d4edda', border: '#27ae60', text: '#155724', icon: '#27ae60' },
        info: { bg: '#cce5ff', border: '#3498db', text: '#004085', icon: '#3498db' }
    };
    const c = colors[type] || colors.info;

    const toast = document.createElement('div');
    toast.id = 'customToast';
    if (type === 'error') {
        toast.className = 'validation-error validation-toast';
    }
    toast.innerHTML = `
        <i class="${icons[type] || icons.info}" style="color:${c.icon}; font-size:18px;"></i>
        <span style="flex:1;">${message}</span>
        <span style="cursor:pointer; font-size:18px; color:${c.text}; opacity:0.6;" onclick="this.parentElement.remove()">&times;</span>
    `;
    toast.style.cssText = `
        position: fixed; top: 20px; left: 50%; transform: translateX(-50%);
        z-index: 99999; display: flex; align-items: center; gap: 12px;
        padding: 14px 22px; min-width: 350px; max-width: 600px;
        ${type === 'error' ? '' : `background: ${c.bg}; border: 1px solid ${c.border}; border-left: 4px solid ${c.border}; color: ${c.text};`}
        border-radius: 8px; font-size: 14px; font-weight: 500;
        box-shadow: 0 4px 20px rgba(0,0,0,0.15);
        animation: toastSlideIn 0.3s ease;
    `;

    // Add animation keyframes if not already present
    if (!document.getElementById('toastStyles')) {
        const style = document.createElement('style');
        style.id = 'toastStyles';
        style.textContent = `
            @keyframes toastSlideIn {
                from { opacity: 0; transform: translateX(-50%) translateY(-20px); }
                to { opacity: 1; transform: translateX(-50%) translateY(0); }
            }
            @keyframes toastSlideOut {
                from { opacity: 1; transform: translateX(-50%) translateY(0); }
                to { opacity: 0; transform: translateX(-50%) translateY(-20px); }
            }
        `;
        document.head.appendChild(style);
    }

    document.body.appendChild(toast);

    // Auto-dismiss after 4 seconds
    setTimeout(() => {
        toast.style.animation = 'toastSlideOut 0.3s ease';
        setTimeout(() => toast.remove(), 300);
    }, 4000);
}

// ========================================
// PRODUCT ACTIONS
// ========================================

function editProduct(productId) {
    // Fetch product data
    fetch(`products.php?action=get_product&product_id=${productId}`)
        .then(response => response.json())
        .then(data => {
            if (data.error) {
                alert('Error loading product: ' + data.error);
                return;
            }

            // Fill form fields
            document.getElementById('edit_product_id').value = data.Product_ID;
            document.getElementById('edit_product_name').value = data.Product_Name;
            document.getElementById('edit_brand').value = data.Brand;
            document.getElementById('edit_category_id').value = data.Category_ID;
            document.getElementById('edit_code_name').value = data.Code_Name;
            document.getElementById('edit_cost_price').value = data.Cost_Price;
            document.getElementById('edit_selling_price').value = data.Selling_Price;

            // Calculate and display profit
            calculateEditProfit();

            // Open modal
            openEditModal();
        })
        .catch(error => {
            console.error('Error:', error);
            alert('Error loading product data. Please try again.');
        });
}

function viewVariants(productId) {
    const variantsContent = document.getElementById('variantsContent');

    if (!variantsContent) {
        alert('Error: Variants modal not found');
        return;
    }

    // Show loading
    variantsContent.innerHTML = `
        <div style="text-align: center; padding: 40px; color: #95a5a6;">
            <i class="fas fa-spinner fa-spin" style="font-size: 2em; margin-bottom: 10px;"></i>
            <p>Loading variants...</p>
        </div>
    `;

    openVariantsModal();

    // Fetch variants
    fetch(`products.php?action=get_variants&product_id=${productId}`)
        .then(response => response.json())
        .then(data => {
            if (data.error) {
                variantsContent.innerHTML = `
                    <div class="empty-state">
                        <i class="fas fa-exclamation-circle"></i>
                        <p>Error loading variants: ${data.error}</p>
                    </div>
                `;
                return;
            }

            if (data.length === 0) {
                variantsContent.innerHTML = `
                    <div class="empty-state">
                        <i class="fas fa-box-open"></i>
                        <h3>No Variants Found</h3>
                        <p>This product has no variants yet.</p>
                    </div>
                `;
                return;
            }

            // Build table
            let html = `
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>SKU</th>
                                <th>Size</th>
                                <th>Color</th>
                                <th>Stock</th>
                            </tr>
                        </thead>
                        <tbody>
            `;

            data.forEach(variant => {
                const stockClass = variant.Stock <= 0 ? 'stock-out' :
                    variant.Stock <= 2 ? 'stock-low' : 'stock-good';

                // Identify if this is a generic/assorted variant that can be distributed
                const isGeneric = ['N/A', 'Assorted', 'MIXED', 'GENERIC'].includes(variant.Size.trim());
                let distributeBtn = '';

                if (isGeneric && variant.Stock > 0) {
                    distributeBtn = `
                        <button class="btn btn-sm btn-warning" style="margin-left: 10px;" 
                                onclick="openDistributeModal(${variant.Variant_ID}, '${variant.SKU}', ${variant.Stock}, '${data[0].Product_Name || 'Product'}')">
                            <i class="fas fa-random"></i> Distribute
                        </button>
                    `;
                }

                html += `
                    <tr>
                        <td><strong>${variant.SKU}</strong></td>
                        <td>${variant.Size} ${variant.Size_Unit}</td>
                        <td>${variant.Color_Name}</td>
                        <td>
                            <div style="display: flex; align-items: center; justify-content: space-between;">
                                <span class="stock-badge ${stockClass}">
                                    ${variant.Stock} units
                                </span>
                                ${distributeBtn}
                            </div>
                        </td>
                    </tr>
                `;
            });

            html += `
                        </tbody>
                    </table>
                </div>
            `;

            // Store globally for distribution modal
            currentProductVariants = data;
            variantsContent.innerHTML = html;
        })
        .catch(error => {
            console.error('Error:', error);
            variantsContent.innerHTML = `
                <div class="empty-state">
                    <i class="fas fa-exclamation-circle"></i>
                    <p>Error loading variants. Please try again.</p>
                </div>
            `;
        });
}

function activateProduct(productId) {
    if (confirm('Activate this product? It will be available for sales again.')) {
        window.location.href = `products.php?action=change_status&product_id=${productId}&status=ACTIVE`;
    }
}

function deactivateProduct(productId) {
    if (confirm('Deactivate this product? It will be hidden from sales but data will be preserved.')) {
        window.location.href = `products.php?action=change_status&product_id=${productId}&status=INACTIVE`;
    }
}

function deleteProduct(productId) {
    if (confirm('⚠️ DELETE PERMANENTLY?\n\nThis will delete:\n• The product\n• All variants\n• All inventory records\n\nThis action CANNOT be undone!\n\nAre you absolutely sure?')) {
        window.location.href = `products.php?action=delete&product_id=${productId}`;
    }
}

// ========================================
// PROFIT CALCULATOR
// ========================================

function calculateProfit() {
    const costPrice = parseFloat(document.getElementById('cost_price').value) || 0;
    const sellingPrice = parseFloat(document.getElementById('selling_price').value) || 0;

    const profitDisplay = document.getElementById('profit_display');
    const profitAmount = document.getElementById('profit_amount');
    const profitPercent = document.getElementById('profit_percent');

    if (!profitDisplay || !profitAmount || !profitPercent) return;

    if (costPrice > 0 && sellingPrice > 0) {
        const profit = sellingPrice - costPrice;
        const percent = (profit / costPrice) * 100;

        profitAmount.textContent = '₱' + profit.toFixed(2);
        profitPercent.textContent = '(' + percent.toFixed(1) + '% markup)';

        // Color code based on profit
        if (profit > 0) {
            profitAmount.style.color = '#27ae60';
            profitDisplay.style.background = '#d4edda';
        } else if (profit < 0) {
            profitAmount.style.color = '#e74c3c';
            profitDisplay.style.background = '#f8d7da';
        } else {
            profitAmount.style.color = '#7f8c8d';
            profitDisplay.style.background = '#f0f9ff';
        }

        profitDisplay.style.display = 'block';
    } else {
        profitDisplay.style.display = 'none';
    }
}

function calculateEditProfit() {
    const costPrice = parseFloat(document.getElementById('edit_cost_price').value) || 0;
    const sellingPrice = parseFloat(document.getElementById('edit_selling_price').value) || 0;

    const profitAmount = document.getElementById('edit_profit_amount');
    const profitPercent = document.getElementById('edit_profit_percent');

    if (!profitAmount || !profitPercent) return;

    if (costPrice > 0 && sellingPrice > 0) {
        const profit = sellingPrice - costPrice;
        const percent = (profit / costPrice) * 100;

        profitAmount.textContent = '₱' + profit.toFixed(2);
        profitPercent.textContent = '(' + percent.toFixed(1) + '% markup)';

        // Color code based on profit
        if (profit > 0) {
            profitAmount.style.color = '#27ae60';
        } else if (profit < 0) {
            profitAmount.style.color = '#e74c3c';
        } else {
            profitAmount.style.color = '#7f8c8d';
        }
    }
}

// ========================================
// FORM VALIDATION
// ========================================

function validateForm() {
    const costPrice = parseFloat(document.getElementById('cost_price').value) || 0;
    const sellingPrice = parseFloat(document.getElementById('selling_price').value) || 0;

    // Validate prices
    if (costPrice <= 0) {
        showToast('Cost price must be greater than 0', 'error');
        return false;
    }

    if (sellingPrice <= 0) {
        showToast('Selling price must be greater than 0', 'error');
        return false;
    }

    if (sellingPrice <= costPrice) {
        showToast(`Selling price (₱${sellingPrice.toFixed(2)}) must be greater than cost price (₱${costPrice.toFixed(2)})`, 'error');
        return false;
    }

    // Check if at least one variant is selected
    const sizes = document.querySelectorAll('select[name="sizes[]"]');
    const colors = document.querySelectorAll('select[name="colors[]"]');

    let hasValidVariant = false;
    for (let i = 0; i < sizes.length; i++) {
        if (sizes[i].value && colors[i].value) {
            hasValidVariant = true;
            break;
        }
    }

    if (!hasValidVariant) {
        showToast('Please add at least one variant (size and color combination)', 'error');
        return false;
    }

    // Validate all quantities > 0
    const quantities = document.querySelectorAll('input[name="quantities[]"]');
    for (let i = 0; i < quantities.length; i++) {
        if (parseInt(quantities[i].value) <= 0 || isNaN(parseInt(quantities[i].value))) {
            showToast('Quantity for variant ' + (i + 1) + ' must be greater than 0.', 'error');
            quantities[i].focus();
            return false;
        }
    }

    return true;
}

function validateEditForm() {
    const costPrice = parseFloat(document.getElementById('edit_cost_price').value) || 0;
    const sellingPrice = parseFloat(document.getElementById('edit_selling_price').value) || 0;

    if (costPrice <= 0) {
        alert('Cost price must be greater than 0');
        return false;
    }

    if (sellingPrice <= 0) {
        alert('Selling price must be greater than 0');
        return false;
    }

    if (sellingPrice <= costPrice) {
        alert(`Selling price (₱${sellingPrice.toFixed(2)}) must be greater than cost price (₱${costPrice.toFixed(2)})`);
        return false;
    }

    return true;
}

// ========================================
// MODAL CLOSE ON OUTSIDE CLICK
// ========================================

window.onclick = function (event) {
    const addModal = document.getElementById('addModal');
    const editModal = document.getElementById('editModal');
    const variantsModal = document.getElementById('variantsModal');

    if (addModal && event.target === addModal) {
        closeAddModal();
    }
    if (editModal && event.target === editModal) {
        closeEditModal();
    }
    if (variantsModal && event.target === variantsModal) {
        closeVariantsModal();
    }
}

// ========================================
// DOM READY
// ========================================

document.addEventListener('DOMContentLoaded', function () {
    // Auto-dismiss alerts after 5 seconds
    const alerts = document.querySelectorAll('.alert-success, .alert-error');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'opacity 0.5s ease';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 500);
        }, 5000);
    });

    // Add profit calculator listeners
    const costPrice = document.getElementById('cost_price');
    const sellingPrice = document.getElementById('selling_price');

    if (costPrice) {
        costPrice.addEventListener('input', calculateProfit);
    }
    if (sellingPrice) {
        sellingPrice.addEventListener('input', calculateProfit);
    }

    // Edit form profit calculator
    const editCostPrice = document.getElementById('edit_cost_price');
    const editSellingPrice = document.getElementById('edit_selling_price');

    if (editCostPrice) {
        editCostPrice.addEventListener('input', calculateEditProfit);
    }
    if (editSellingPrice) {
        editSellingPrice.addEventListener('input', calculateEditProfit);
    }

    // ESC key to close modals
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeAddModal();
            closeEditModal();
            closeVariantsModal();
        }
    });
});

// ============================================
// POS SYSTEM - FUNCTIONALITY
// ============================================

let cart = [];
let currentOrderType = 'walk-in';
let selectedSize = null;
let selectedColor = null;
let currentProductData = null;
let currentDiscount = 0;

// ============================================
// CART PERSISTENCE (RESTORE ON LOAD)
// ============================================
// Track whether cart has been restored from DB (prevents clearing DB on initial load)
let _cartRestored = false;

if (typeof initialCartState !== 'undefined' && initialCartState) {
    try {
        if (initialCartState.cart_data) {
            const parsedCart = JSON.parse(initialCartState.cart_data);
            if (Array.isArray(parsedCart)) {
                cart = parsedCart;
            }
        }
        if (initialCartState.order_type) {
            currentOrderType = initialCartState.order_type;
            const radios = document.querySelectorAll('input[name="order_type"]');
            if (radios.length > 0) {
                radios.forEach(r => { if (r.value === currentOrderType) r.checked = true; });
            }
        }

        setTimeout(() => {
            const dp = document.getElementById('discountPercentage');
            const df = document.getElementById('discountFixed');
            const discountArea = document.getElementById('discountInputArea');

            let hasDiscount = false;
            if (dp && initialCartState.discount_percentage > 0) {
                dp.value = initialCartState.discount_percentage;
                hasDiscount = true;
            }
            if (df && initialCartState.discount_fixed > 0) {
                df.value = initialCartState.discount_fixed;
                hasDiscount = true;
            }

            if (hasDiscount && discountArea) {
                discountArea.style.display = 'flex';
            }

            // Mark as restored so saveCartState won't accidentally clear it
            _cartRestored = true;

            if (cart.length > 0 || hasDiscount) {
                updateCart();
            }
        }, 100);
    } catch (e) {
        console.error("Error restoring cart state:", e);
        _cartRestored = true; // Still mark restored even on error
    }
} else {
    // No saved session — safe to allow saves immediately
    _cartRestored = true;
}

function saveCartState() {
    if (typeof initialCartState === 'undefined') return; // Not on POS page
    // Guard: do not overwrite a saved session before restore has completed
    if (!_cartRestored) return;

    const dp = document.getElementById('discountPercentage');
    const df = document.getElementById('discountFixed');
    const discountPercentage = dp ? (parseFloat(dp.value) || 0) : 0;
    const discountFixed = df ? (parseFloat(df.value) || 0) : 0;

    const payload = {
        action: (cart.length === 0 && discountPercentage === 0 && discountFixed === 0) ? 'clear' : 'save',
        cart: cart,
        discountPercentage: discountPercentage,
        discountFixed: discountFixed,
        orderType: currentOrderType
    };

    fetch('save_cart_session.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    }).catch(err => console.error('Failed to save cart state:', err));
}

let subtotalElem, discountLine, discountElem, cartCountBadge, checkoutBtn;

function calculatePosPromoBreakdown(items) {
    const pricedItems = items.map(item => {
        const variant = typeof variantsData !== 'undefined'
            ? variantsData.find(v => v.Variant_ID == item.variant_id)
            : null;
        const productId = variant ? String(variant.Product_ID) : '';
        const variantId = (item.variant_id !== undefined && item.variant_id !== null) ? String(item.variant_id) : '';
        const promo = productId && typeof activePromos !== 'undefined'
            ? activePromos.find(candidate => {
                if (String(candidate.Discount_Type || '').toUpperCase() === 'B1T1') {
                    return (candidate.B1T1_Product_IDs || '')
                        .split(',')
                        .map(id => id.trim())
                        .includes(productId);
                }
                // Non-B1T1 promos (PERCENTAGE / FIXED) are scoped to variants
                // via Variant_IDs — same matcher as the server-side checkout.
                const variantIds = (candidate.Variant_IDs || '').split(',').map(id => id.trim());
                return variantId !== '' && variantIds.includes(variantId);
            })
            : null;

        return {
            ...item,
            promoName: promo ? promo.Promo_Name : '',
            discount: 0,
            _promo: promo,
            _productId: productId
        };
    });

    const b1t1Groups = new Map();
    pricedItems.forEach(item => {
        if (!item._promo) return;

        const promoType = String(item._promo.Discount_Type || '').toUpperCase();
        if (promoType === 'B1T1') {
            const key = `${item._promo.Promo_ID}_${item._productId}`;
            if (!b1t1Groups.has(key)) b1t1Groups.set(key, []);
            b1t1Groups.get(key).push(item);
            return;
        }

        if (promoType === 'PERCENTAGE') {
            item.discount = (item.price * item.quantity) * (parseFloat(item._promo.Discount_Value) / 100);
        } else if (promoType === 'FIXED') {
            item.discount = parseFloat(item._promo.Discount_Value) * item.quantity;
        }
    });

    b1t1Groups.forEach(group => {
        let freeQty = Math.floor(group.reduce((total, item) => total + Number(item.quantity || 0), 0) / 2);
        group.forEach(item => {
            const itemFreeQty = Math.min(freeQty, Number(item.quantity || 0));
            item.discount = itemFreeQty * Number(item.price || 0);
            freeQty -= itemFreeQty;
        });
    });

    const resultItems = pricedItems.map(({ _promo, _productId, ...item }) => item);
    return {
        items: resultItems,
        totalDiscount: resultItems.reduce((total, item) => total + item.discount, 0)
    };
}

function updateCart() {
    const cartContainer = document.getElementById('cartContainer');
    const cartGrandTotal = document.getElementById('cartGrandTotal');
    const discountValueDisplay = document.getElementById('discountValueDisplay');
    const fixedDiscountLine = document.getElementById('fixedDiscountLine');
    const fixedDiscountElem = document.getElementById('cartFixedDiscount');
    const discountFixedInput = document.getElementById('discountFixed');
    const discountPercentageInput = document.getElementById('discountPercentage');

    // Ensure they are initialized if not already
    if (!subtotalElem) subtotalElem = document.getElementById('cartSubtotal');
    if (!discountLine) discountLine = document.getElementById('discountLine');
    if (!discountElem) discountElem = document.getElementById('cartDiscount');
    // FIX: use correct ID — the badge has id="cartItemCount" not class "cart-count-badge"
    if (!cartCountBadge) cartCountBadge = document.getElementById('cartItemCount');
    if (!checkoutBtn) checkoutBtn = document.getElementById('checkoutBtn');

    // Explicitly look up promo elements (do NOT rely on implicit window[id] globals)
    const promoLine = document.getElementById('promoLine');
    const promoDiscountElem = document.getElementById('promoDiscount');

    if (!cartContainer || !cartGrandTotal || !checkoutBtn) return;

    if (cart.length === 0) {
        cartContainer.innerHTML = `
            <div class="empty-cart-v2">
                <div class="empty-icon-v2">🧺</div>
                <p class="empty-text-v2">Your basket is currently empty</p>
                <span class="empty-subtext-v2">Select items from the product grid to begin</span>
            </div>
        `;
        cartGrandTotal.textContent = '₱0.00';
        if (subtotalElem) subtotalElem.textContent = '₱0.00';
        if (discountLine) discountLine.style.display = 'none';
        if (fixedDiscountLine) fixedDiscountLine.style.display = 'none';
        if (promoLine) promoLine.style.display = 'none'; // Added for promo line
        if (cartCountBadge) cartCountBadge.textContent = '0';
        checkoutBtn.disabled = true;
        saveCartState();
        return;
    }

    let html = '';
    let subtotal = 0;
    let totalQty = 0;

    const promoBreakdown = calculatePosPromoBreakdown(cart);
    const promoDiscountTotal = promoBreakdown.totalDiscount;
    const itemsWithPromos = promoBreakdown.items;

    itemsWithPromos.forEach((item, index) => {
        // Skip freebies in cart display - they'll show in checkout modal instead
        if (item.is_freebie) return;

        subtotal += (item.price * item.quantity);
        totalQty += item.quantity;

        const itemPriceDisplay = `<div class="cart-item-price-v2">₱${(item.price * item.quantity).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>`;
        const promoLabel = item.promoName ? `<div style="font-size:10px; color:#27ae60; font-weight:700; margin-top:4px;"><i class="fas fa-tag"></i> ${item.promoName} (-₱${item.discount.toFixed(2)})</div>` : '';

        // Resolve the actual variant/product image (variant image preferred —
        // variantsData already carries the resolved URL per variant).
        const imgVariant = (typeof variantsData !== 'undefined') ? variantsData.find(v => v.Variant_ID == item.variant_id) : null;
        const imgSrc = String(item.image || (imgVariant && imgVariant.Image_Path) || '').replace(/"/g, '&quot;');
        const itemImgHtml = imgSrc
            ? `<img src="${imgSrc}" alt="" style="width:100%;height:100%;object-fit:cover;" onerror="this.nextElementSibling.style.display='flex';this.remove();"><span style="display:none;font-size:1.2rem;">👟</span>`
            : `<span style="font-size: 1.2rem;">👟</span>`;

        html += `
            <div class="cart-item-v2">
                <div class="item-img-mini">
                    ${itemImgHtml}
                </div>
                <div class="cart-item-info-v2">
                    <div class="cart-item-name-v2">${item.brand} ${item.name}</div>
                    <div class="cart-item-meta-v2">${item.variant_display}</div>
                    ${itemPriceDisplay}
                    ${promoLabel}
                </div>
                <div class="cart-item-controls-v2">
                    <button class="qty-btn-v2" data-action="decrease" data-index="${index}" title="Decrease Qty"><i class="fas fa-minus"></i></button>
                    <span class="qty-val-v2">${item.quantity}</span>
                    <button class="qty-btn-v2 plus" data-action="increase" data-index="${index}" title="Increase Qty"><i class="fas fa-plus"></i></button>
                    <button class="qty-btn-v2 delete" data-action="remove" data-index="${index}" title="Void/Remove Item" style="margin-left: 8px; background: #fee2e2; color: #ef4444;"><i class="fas fa-trash-alt"></i></button>
                </div>
            </div>
        `;
    });

    const discountPercentage = parseFloat(discountPercentageInput?.value) || 0;
    const discountFixed = parseFloat(discountFixedInput?.value) || 0;

    // Mutual Exclusivity
    if (discountPercentage > 0) {
        if (discountFixedInput) discountFixedInput.disabled = true;
    } else {
        if (discountFixedInput) discountFixedInput.disabled = false;
    }

    if (discountFixed > 0) {
        if (discountPercentageInput) discountPercentageInput.disabled = true;
    } else {
        if (discountPercentageInput) discountPercentageInput.disabled = false;
    }

    const discountFromPercent = subtotal * (discountPercentage / 100);
    const manualDiscount = discountFromPercent + discountFixed;
    let netTotal = Math.max(0, subtotal - manualDiscount - promoDiscountTotal);

    // Exchange Credit: subtract from total if in exchange mode
    let displayTotal = netTotal;
    const exchangeLine = document.getElementById('exchangeLine');
    const exchangeCreditVal = document.getElementById('exchangeCreditVal');
    if (typeof isExchange !== 'undefined' && isExchange) {
        displayTotal = Math.max(0, netTotal - exchangeCredit);
        if (exchangeLine) exchangeLine.style.display = 'flex';
        if (exchangeCreditVal) exchangeCreditVal.textContent = '-₱' + exchangeCredit.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    } else {
        if (exchangeLine) exchangeLine.style.display = 'none';
    }

    cartContainer.innerHTML = html;
    cartGrandTotal.textContent = '₱' + displayTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    if (subtotalElem) subtotalElem.textContent = '₱' + subtotal.toLocaleString('en-PH', { minimumFractionDigits: 2 });

    // Promo Discount Display
    if (promoDiscountTotal > 0) {
        if (promoLine) promoLine.style.display = 'flex';
        if (promoDiscountElem) promoDiscountElem.textContent = '-₱' + promoDiscountTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    } else {
        if (promoLine) promoLine.style.display = 'none';
    }

    // Show/Hide Percentage Discount
    if (discountPercentage > 0) {
        if (discountLine) discountLine.style.display = 'flex';
        if (discountElem) discountElem.textContent = '-₱' + discountFromPercent.toLocaleString('en-PH', { minimumFractionDigits: 2 });
        if (discountValueDisplay) discountValueDisplay.textContent = discountPercentage;
    } else {
        if (discountLine) discountLine.style.display = 'none';
        if (discountValueDisplay) discountValueDisplay.textContent = '0';
    }

    // Show/Hide Fixed Discount
    if (discountFixed > 0) {
        if (fixedDiscountLine) fixedDiscountLine.style.display = 'flex';
        if (fixedDiscountElem) fixedDiscountElem.textContent = '-₱' + discountFixed.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    } else {
        if (fixedDiscountLine) fixedDiscountLine.style.display = 'none';
    }

    checkoutBtn.disabled = false;
    if (cartCountBadge) cartCountBadge.textContent = totalQty;
    saveCartState();

    // Cart Control Event Listeners
    setTimeout(() => {
        const qtyBtns = document.querySelectorAll('.qty-btn-v2');
        qtyBtns.forEach(btn => {
            btn.removeEventListener('click', handleCartControl);
            btn.addEventListener('click', handleCartControl);
        });
    }, 0);
}

function handleCartControl(e) {
    const btn = e.target.closest('.qty-btn-v2');
    if (!btn) return;

    // Single-owner: qty-button clicks are fully handled here. Stop propagation
    // so the delegated #cartContainer handler doesn't process the same click a
    // second time (previously caused instant changes + double increments).
    e.stopPropagation();

    const action = btn.getAttribute('data-action');
    const index = parseInt(btn.getAttribute('data-index'));

    if (isNaN(index) || index < 0 || index >= cart.length) return;

    const item = cart[index];

    if (action === 'increase') {
        if (item.quantity < item.max_stock) {
            item.quantity++;

            // Update freebie quantity to match total shoes qty if this is a shoe
            if (item.is_shoes && typeof freebieVariants !== 'undefined' && freebieVariants.length > 0) {
                const freebie = freebieVariants[0];
                const totalShoesQty = cart.reduce((s, it) => s + ((it.is_shoes) ? it.quantity : 0), 0);
                const desiredQty = Math.min(totalShoesQty, parseInt(freebie.Stock || 0));
                const freebieIndex = cart.findIndex(i => i.is_freebie && i.variant_id == freebie.Variant_ID);
                if (freebieIndex > -1) {
                    cart[freebieIndex].quantity = desiredQty;
                } else if (desiredQty > 0) {
                    cart.push({
                        variant_id: freebie.Variant_ID,
                        brand: freebie.Brand,
                        name: freebie.Product_Name,
                        variant_display: freebie.Size + (freebie.Size_Unit ? ' ' + freebie.Size_Unit : '') + ' / ' + freebie.Color_Name,
                        price: 0,
                        quantity: desiredQty,
                        max_stock: freebie.Stock,
                        is_freebie: true
                    });
                }
            }
        }
    } else if (action === 'decrease') {
        if (item.quantity > 1) {
            // Password-gated: NEVER change the quantity here. It is decreased
            // only inside the verified callback; Cancel/X leaves it untouched.
            const itemDesc = `${item.brand} ${item.name}`;
            const targetQty = item.quantity - 1;
            showPasswordModal(
                `Reduce quantity of "${itemDesc}"?`,
                function () {
                    const idx = cart.indexOf(item);
                    if (idx === -1) return;
                    cart[idx].quantity--;
                    // Update freebie quantity to match total shoes qty if this is a shoe
                    if (cart[idx].is_shoes && typeof freebieVariants !== 'undefined' && freebieVariants.length > 0) {
                        const freebie = freebieVariants[0];
                        const totalShoesQty = cart.reduce((s, it) => s + ((it.is_shoes) ? it.quantity : 0), 0);
                        const desiredQty = Math.min(totalShoesQty, parseInt(freebie.Stock || 0));
                        const freebieIndex = cart.findIndex(i => i.is_freebie && i.variant_id == freebie.Variant_ID);
                        if (freebieIndex > -1) {
                            cart[freebieIndex].quantity = desiredQty;
                        }
                    }
                    updateCart();
                },
                'REDUCE_QTY',
                `Reduced "${itemDesc}" to ${targetQty}`
            );
            return; // Wait for password verification — quantity unchanged
        }
        removeFromCart(index);
        return;
    } else if (action === 'remove') {
        // Same password-gated removal the delegated handler used; kept here
        // because propagation is stopped above.
        removeFromCart(index);
        return;
    }

    updateCart();
}

function performRemoveItemFromCart(index, item) {
    // Verify index is still valid (in case cart changed)
    if (index < 0 || index >= cart.length) return;

    // If removing shoes, also remove associated freebies
    cart.splice(index, 1);
    if (item.is_shoes && typeof freebieVariants !== 'undefined' && freebieVariants.length > 0) {
        const freebie = freebieVariants[0];
        const totalShoesQty = cart.reduce((s, it) => s + ((it.is_shoes) ? it.quantity : 0), 0);
        const desiredQty = Math.min(totalShoesQty, parseInt(freebie.Stock || 0));
        const freebieIndex = cart.findIndex(i => i.is_freebie && i.variant_id == freebie.Variant_ID);
        if (freebieIndex > -1) {
            if (desiredQty > 0) cart[freebieIndex].quantity = desiredQty;
            else cart.splice(freebieIndex, 1);
        }
    }
    updateCart();
    showSuccessAlert('Item removed from cart.');
}

// Discount Handling V2
document.addEventListener('input', function (e) {
    if (e.target.id === 'discountPercentage' || e.target.id === 'discountFixed') {
        updateCart();
    }
});

document.addEventListener('click', function (e) {
    const btn = e.target.closest('#addDiscountBtn');
    if (btn) {
        const area = document.getElementById('discountInputArea');
        if (area) {
            area.style.display = (area.style.display === 'none') ? 'flex' : 'none';
            if (area.style.display === 'flex') {
                document.getElementById('discountPercentage').focus();
            }
        }
    }
});

// ============================================
// PASSWORD VERIFICATION MODAL LOGIC
// ============================================

let pendingPasswordAction = null;
let pendingActionType = '';
let pendingItemDetails = '';

function showPasswordModal(message, callback, actionType, itemDetails = '') {
    pendingPasswordAction = callback;
    pendingActionType = actionType;
    pendingItemDetails = itemDetails;

    const modal = document.getElementById('passwordModal');
    const msgElem = document.getElementById('passwordModalMessage');
    const input = document.getElementById('confirmPasswordInput');
    const errorDisp = document.getElementById('passwordError');

    if (!modal) {
        // Fallback if modal not found
        if (confirm(message + " (Password check skipped - Modal missing)")) callback();
        return;
    }

    msgElem.textContent = message;
    input.value = '';
    errorDisp.style.display = 'none';
    modal.style.display = 'block';

    setTimeout(() => input.focus(), 200);

    // Support Enter key
    input.onkeydown = function (e) {
        if (e.key === 'Enter') verifyPasswordAction();
    };
}

let isVerifyingPassword = false;

function verifyPasswordAction() {
    const password = document.getElementById('confirmPasswordInput').value;
    const errorDisp = document.getElementById('passwordError');
    const confirmBtn = document.querySelector('.complete-btn');

    if (isVerifyingPassword) return;

    if (!password) {
        errorDisp.textContent = 'Please enter your password.';
        errorDisp.style.display = 'block';
        return;
    }

    isVerifyingPassword = true;
    if (confirmBtn) {
        confirmBtn.disabled = true;
        confirmBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';
    }
    errorDisp.style.display = 'none';

    fetch('verify_password.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            password: password,
            action_type: pendingActionType,
            item_details: pendingItemDetails
        })
    })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                const actionToRun = pendingPasswordAction;
                closePasswordModal();
                if (actionToRun) actionToRun();
            } else {
                errorDisp.textContent = data.message || 'Incorrect password.';
                errorDisp.style.display = 'block';
                if (confirmBtn) {
                    confirmBtn.disabled = false;
                    confirmBtn.innerHTML = '<i class="fas fa-check-circle"></i> Confirm';
                }
                isVerifyingPassword = false;
            }
        })
        .catch(err => {
            console.error('Password verification error:', err);
            errorDisp.textContent = 'System error. Please try again.';
            errorDisp.style.display = 'block';
            if (confirmBtn) {
                confirmBtn.disabled = false;
                confirmBtn.innerHTML = '<i class="fas fa-check-circle"></i> Confirm';
            }
            isVerifyingPassword = false;
        });
}

function closePasswordModal() {
    const modal = document.getElementById('passwordModal');
    const confirmBtn = document.querySelector('.complete-btn');
    const input = document.getElementById('confirmPasswordInput');
    const errorDisp = document.getElementById('passwordError');

    if (modal) modal.style.display = 'none';
    if (input) input.value = '';
    if (errorDisp) errorDisp.style.display = 'none';
    if (confirmBtn) {
        confirmBtn.disabled = false;
        confirmBtn.innerHTML = '<i class="fas fa-check-circle"></i> Confirm';
    }

    pendingPasswordAction = null;
    isVerifyingPassword = false;
}

function showConfirmModal(message, callback, options = {}) {
    const modal = document.getElementById('customConfirmModal');
    const msgElem = document.getElementById('confirmMessage');
    const okBtn = document.getElementById('confirmOkBtn');
    const cancelBtn = document.getElementById('confirmCancelBtn');
    const iconElem = document.getElementById('confirmIcon');
    const titleElem = document.getElementById('confirmTitle');

    if (!modal || !msgElem || !okBtn || !cancelBtn) {
        if (confirm(message)) callback();
        return;
    }

    // Set icon and title
    if (iconElem) {
        iconElem.className = 'confirm-icon fas ' + (options.icon || 'fa-question-circle');
        iconElem.style.color = options.iconColor || '#D63B30';
    }
    if (titleElem) titleElem.textContent = options.title || 'Confirm Action';
    msgElem.textContent = message;

    // Style OK button
    if (options.okGreen) {
        okBtn.className = 'confirm-ok-btn green';
    } else {
        okBtn.className = 'confirm-ok-btn';
    }
    okBtn.innerHTML = `<i class="fas ${options.okIcon || 'fa-check'}"></i> ${options.okLabel || 'Confirm'}`;

    modal.style.display = 'flex';
    modal.style.alignItems = 'center';
    modal.style.justifyContent = 'center';
    modal.style.zIndex = '999999';

    const newOkBtn = okBtn.cloneNode(true);
    okBtn.parentNode.replaceChild(newOkBtn, okBtn);
    const newCancelBtn = cancelBtn.cloneNode(true);
    cancelBtn.parentNode.replaceChild(newCancelBtn, cancelBtn);

    newOkBtn.addEventListener('click', function () {
        modal.style.display = 'none';
        callback();
    });
    newCancelBtn.addEventListener('click', function () {
        modal.style.display = 'none';
    });
}

function showPromptModal(message, defaultValue, callback, options = {}) {
    let modal = document.getElementById('customPromptModal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'customPromptModal';
        modal.className = 'modal';
        modal.style.cssText = 'display:none; position:fixed; z-index:999999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.75); backdrop-filter:blur(8px); align-items:center; justify-content:center;';
        modal.innerHTML = `
            <div class="modal-content confirm-modal-content" style="max-width:380px !important; border-radius:16px; padding:22px 24px !important; background:var(--bg-card, #1e1e1e); border:1px solid var(--border-color, #333); box-shadow:0 20px 50px rgba(0,0,0,0.5); text-align:left;">
                <div style="display:flex; align-items:center; gap:12px; margin-bottom:14px;">
                    <div id="promptIconWrapper" style="width:40px; height:40px; border-radius:10px; background:rgba(193,27,23,0.12); color:var(--accent-primary, #c11b17); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                        <i class="fas fa-truck" id="promptIcon" style="font-size:18px;"></i>
                    </div>
                    <div>
                        <h3 id="promptTitle" style="margin:0; font-size:16px; font-weight:700; color:var(--text-primary, #fff); line-height:1.2;">Enter Information</h3>
                        <p id="promptSubtitle" style="margin:2px 0 0; font-size:12px; color:var(--text-secondary, #aaa);"></p>
                    </div>
                </div>
                <p id="promptMessage" style="margin:0 0 12px; font-size:13px; color:var(--text-primary, #ddd); line-height:1.4;"></p>
                <div style="margin-bottom:18px;">
                    <input type="text" id="promptInput" style="width:100%; padding:10px 12px; background:var(--bg-primary, #121212); border:1px solid var(--border-color, #444); border-radius:8px; color:var(--text-primary, #fff); font-size:14px; font-weight:600; box-sizing:border-box; outline:none;" />
                </div>
                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <button id="promptCancelBtn" type="button" class="confirm-cancel-btn" style="padding:8px 16px; border-radius:8px;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button id="promptOkBtn" type="button" class="confirm-ok-btn" style="padding:8px 18px; border-radius:8px;">
                        <i class="fas fa-check"></i> Confirm
                    </button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
    }

    const msgElem = document.getElementById('promptMessage');
    const inputElem = document.getElementById('promptInput');
    const okBtn = document.getElementById('promptOkBtn');
    const cancelBtn = document.getElementById('promptCancelBtn');
    const iconElem = document.getElementById('promptIcon');
    const titleElem = document.getElementById('promptTitle');
    const subtitleElem = document.getElementById('promptSubtitle');

    if (titleElem) titleElem.textContent = options.title || 'Confirm Input';
    if (subtitleElem) {
        subtitleElem.textContent = options.subtitle || '';
        subtitleElem.style.display = options.subtitle ? 'block' : 'none';
    }
    if (msgElem) msgElem.textContent = message;
    if (inputElem) {
        inputElem.value = defaultValue !== undefined ? defaultValue : '';
        inputElem.type = options.inputType || 'text';
        if (options.min !== undefined) inputElem.min = options.min;
        if (options.step !== undefined) inputElem.step = options.step;
        if (options.placeholder !== undefined) inputElem.placeholder = options.placeholder;
    }
    if (iconElem && options.icon) {
        iconElem.className = 'fas ' + options.icon;
    }

    modal.style.display = 'flex';
    if (inputElem) {
        setTimeout(() => {
            inputElem.focus();
            inputElem.select();
        }, 100);
    }

    const newOkBtn = okBtn.cloneNode(true);
    okBtn.parentNode.replaceChild(newOkBtn, okBtn);
    const newCancelBtn = cancelBtn.cloneNode(true);
    cancelBtn.parentNode.replaceChild(newCancelBtn, cancelBtn);

    const submitVal = () => {
        const val = inputElem ? inputElem.value : '';
        modal.style.display = 'none';
        callback(val);
    };

    newOkBtn.addEventListener('click', submitVal);
    newCancelBtn.addEventListener('click', () => {
        modal.style.display = 'none';
        callback(null);
    });

    inputElem.onkeydown = function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            submitVal();
        } else if (e.key === 'Escape') {
            e.preventDefault();
            modal.style.display = 'none';
            callback(null);
        }
    };
}

// ============================================
// CART MANAGEMENT
// ============================================

function addToCart(variantId, productBrand, productName, variantDisplay, price, stock) {
    showConfirmModal(
        `Add "${productBrand} ${productName}" (${variantDisplay}) to cart?`,
        function () {
            const existingIndex = cart.findIndex(item => item.variant_id === variantId);
            let shoeAdded = false;

            if (existingIndex > -1) {
                if (cart[existingIndex].quantity < stock) {
                    cart[existingIndex].quantity++;
                } else {
                    showConfirmModal(
                        `Maximum stock reached! Only ${stock} unit(s) available.`,
                        function () { },
                        { title: 'Stock Limit', icon: 'fa-exclamation-triangle', okLabel: 'OK', okIcon: 'fa-check', okGreen: false }
                    );
                    return;
                }
            } else {
                // Check if this is a shoe product
                const vData = typeof variantsData !== 'undefined' ? variantsData.find(v => v.Variant_ID == variantId) : null;
                const isShoesCategory = vData && vData.Category_ID == SHOES_CATEGORY_ID;

                cart.push({
                    variant_id: variantId,
                    brand: productBrand,
                    name: productName,
                    variant_display: variantDisplay,
                    price: price,
                    quantity: 1,
                    max_stock: stock,
                    is_shoes: isShoesCategory
                });

                shoeAdded = isShoesCategory;
            }

            // Auto-add or update freebies if shoes were added
            if (shoeAdded && typeof freebieVariants !== 'undefined' && freebieVariants.length > 0) {
                const freebie = freebieVariants[0]; // Get first available freebie
                // total shoes quantity across cart
                const totalShoesQty = cart.reduce((sum, it) => sum + ((it.is_shoes) ? it.quantity : 0), 0);
                const desiredQty = Math.min(totalShoesQty, parseInt(freebie.Stock || 0));

                // Check if freebie already exists in cart
                const freebieIndex = cart.findIndex(item => item.is_freebie && item.variant_id == freebie.Variant_ID);

                if (freebieIndex > -1) {
                    cart[freebieIndex].quantity = desiredQty;
                } else if (desiredQty > 0) {
                    cart.push({
                        variant_id: freebie.Variant_ID,
                        brand: freebie.Brand,
                        name: freebie.Product_Name,
                        variant_display: freebie.Size + (freebie.Size_Unit ? ' ' + freebie.Size_Unit : '') + ' / ' + freebie.Color_Name,
                        price: 0,
                        quantity: desiredQty,
                        max_stock: freebie.Stock,
                        is_freebie: true
                    });
                }
            }

            updateCart();
            showSuccessAlert(`Added ${productBrand} ${productName} to cart.`);
            closeVariantModal(); // Reverted: Go back to POS grid as requested
        },
        { title: 'Add to Cart', icon: 'fa-cart-plus', iconColor: '#27ae60', okGreen: true, okLabel: 'Add', okIcon: 'fa-plus' }
    );
}

function clearCart() {
    if (cart.length === 0) return;

    // Map cart items to a readable details string containing brand, name, variant, and quantity
    const itemsDescription = cart.map(item => {
        return `${item.brand} ${item.name} (${item.variant_display}) x${item.quantity}`;
    }).join(', ');

    const itemCountForLog = cart.reduce((sum, item) => sum + item.quantity, 0);
    const uniqueItemCount = cart.length;

    showPasswordModal(
        'Are you sure you want to clear the entire cart? This action is monitored.',
        function () {
            cart = [];
            updateCart();
            showSuccessAlert(`Cart cleared successfully. (${itemCountForLog} total pieces of ${uniqueItemCount} items removed)`);
        },
        'CLEAR_CART',
        `Cleared Cart: ${itemsDescription}`
    );
}

function increaseQuantity(index) {
    if (cart[index].quantity < cart[index].max_stock) {
        cart[index].quantity++;
        updateCart();
    } else {
        showWarningAlert('Maximum stock reached for this item!');
    }
}

function decreaseQuantity(index) {
    if (cart[index].quantity > 1) {
        const item = cart[index];
        showPasswordModal(
            `Reduce quantity of "${item.brand} ${item.name}"?`,
            function () {
                cart[index].quantity--;
                updateCart();
            },
            'REDUCE_QTY',
            `Reduced "${item.brand} ${item.name}" to ${item.quantity - 1}`
        );
    } else {
        removeFromCart(index);
    }
}

function removeFromCart(index) {
    const item = cart[index];
    showPasswordModal(
        `Remove "${item.brand} ${item.name}" from cart?`,
        function () {
            cart.splice(index, 1);
            updateCart();
        },
        'REMOVE_ITEM',
        `Removed "${item.brand} ${item.name}" from cart`
    );
}

function getCartTotal() {
    return cart.reduce((sum, item) => sum + (item.price * item.quantity), 0);
}

// ========================================
// VARIANT MODAL
// ========================================

function openVariantModal(productId, brand, name, preSelectVariantId = null) {
    const modal = document.getElementById('variantModal');
    const modalBrand = document.getElementById('modalBrand');
    const modalProductName = document.getElementById('modalProductName');
    const variantOptionsDiv = document.getElementById('variantOptions');

    if (!modal || !modalBrand || !modalProductName || !variantOptionsDiv) return;

    selectedSize = null;
    selectedColor = null;
    currentProductData = { productId, brand, name };

    modalBrand.textContent = brand;
    modalProductName.textContent = name;

    const variants = variantsData.filter(v => v.Product_ID == productId && parseInt(v.Quantity_In_Stock) > 0);
    const uniqueSizes = [...new Set(variants.map(v => v.Size ? `${v.Size}${v.Size_Unit || ''}` : 'N/A'))];    // If we have a preSelectVariantId from barcode search, find its size and auto-select
    if (preSelectVariantId) {
        const matchedVariant = variantsData.find(v => v.Variant_ID == preSelectVariantId);
        if (matchedVariant) {
            // Store the variant ID for later auto-selection after modal opens
            currentProductData.preSelectVariantId = preSelectVariantId;
        }
    }

    let html = `
        <div class="variant-section-title"><i class="fas fa-ruler"></i> Select Size</div>
        <div class="size-selector">
    `;

    uniqueSizes.forEach(size => {
        html += `<button class="size-option" data-size="${size}" data-product-id="${productId}">${size}</button>`;
    });

    html += `
        </div>
        <div id="colorSection" class="color-section" style="display:none;">
            <div class="variant-section-title"><i class="fas fa-palette"></i> Select Color / Variant</div>
            <div id="colorOptions" class="color-grid"></div>
        </div>
    `;

    variantOptionsDiv.innerHTML = html;
    modal.style.display = 'block';

    // Auto-select the variant if we're searching by barcode
    if (currentProductData.preSelectVariantId) {
        const matchedVariant = variantsData.find(v => v.Variant_ID == currentProductData.preSelectVariantId);
        if (matchedVariant) {
            const variantSize = matchedVariant.Size ? `${matchedVariant.Size}${matchedVariant.Size_Unit || ''}` : 'N/A';
            // Trigger size selection
            setTimeout(() => {
                const sizeBtn = document.querySelector(`.size-option[data-size="${variantSize}"]`);
                if (sizeBtn) {
                    sizeBtn.click();
                    // After size is selected, auto-select the color
                    setTimeout(() => {
                        const colorOption = document.querySelector(`.color-option[data-variant-id="${currentProductData.preSelectVariantId}"]`);
                        if (colorOption) colorOption.click();
                    }, 100);
                }
            }, 100);
        }
    }
}

function openBarcodeVariantModal(product) {
    const modal = document.getElementById('variantModal');
    const modalBrand = document.getElementById('modalBrand');
    const modalProductName = document.getElementById('modalProductName');
    const variantOptionsDiv = document.getElementById('variantOptions');

    if (!modal || !modalBrand || !modalProductName || !variantOptionsDiv) return;

    currentProductData = {
        productId: product.Product_ID,
        brand: product.Brand,
        name: product.Product_Name
    };

    modalBrand.textContent = product.Brand || '';
    modalProductName.textContent = product.Product_Name || '';

    const sizeText = [product.Size, product.Size_Unit].filter(Boolean).join(' ');
    const colorText = product.Color_Name || 'N/A';
    const stock = parseInt(product.Stock || 0);
    const price = parseFloat(product.Price || 0).toFixed(2);
    const sku = product.SKU || 'N/A';
    const barcode = product.Barcode || 'N/A';
    const category = product.Category_Name || 'N/A';
    const stockLabel = stock <= 0 ? 'Out of Stock' : `${stock} in stock`;
    const stockClass = stock <= 0 ? 'out-of-stock' : (stock <= 2 ? 'low-stock' : '');
    const imageSrc = product.Product_Image_Path || 'https://via.placeholder.com/420x420?text=No+Image';

    variantOptionsDiv.innerHTML = `
        <div class="barcode-modal-layout">
            <div class="barcode-modal-grid">
                <div class="barcode-modal-image">
                    <img src="${imageSrc}" alt="${product.Product_Name || 'Product Image'}" onerror="this.src='https://via.placeholder.com/420x420?text=No+Image'">
                </div>
                <div class="barcode-modal-details">
                    <div class="barcode-detail-header">
                        <div class="barcode-detail-title">${sizeText || 'N/A'} · ${colorText}</div>
                        <div class="barcode-detail-price">₱${price}</div>
                    </div>
                    <div class="barcode-detail-subtitle">${product.Brand || ''}</div>
                    <div class="barcode-modal-info">
                        <div class="barcode-info-row">
                            <span>SKU</span>
                            <strong>${sku}</strong>
                        </div>
                        <div class="barcode-info-row">
                            <span>Barcode</span>
                            <strong>${barcode}</strong>
                        </div>
                        <div class="barcode-info-row">
                            <span>Category</span>
                            <strong>${category}</strong>
                        </div>
                        <div class="barcode-info-row">
                            <span>Stock</span>
                            <strong class="${stock <= 0 ? 'stock-out' : stock <= 2 ? 'stock-low' : 'stock-good'}">${stockLabel}</strong>
                        </div>
                    </div>
                </div>
            </div>
            <div class="barcode-modal-actions">
                <button id="barcodeCloseBtn" type="button" class="btn barcode-btn-secondary">Close</button>
                <button id="barcodeAddToCartBtn" type="button" class="btn btn-primary barcode-btn-primary">Add to Cart</button>
            </div>
        </div>
    `;

    modal.style.display = 'block';

    const addBtn = document.getElementById('barcodeAddToCartBtn');
    if (addBtn) {
        addBtn.addEventListener('click', function () {
            addToCart(product.Variant_ID, product.Brand, product.Product_Name, `${sizeText}${sizeText && colorText ? ' / ' : ''}${colorText}`, parseFloat(product.Price || 0), stock);
        });
    }

    const closeBtn = document.getElementById('barcodeCloseBtn');
    if (closeBtn) {
        closeBtn.addEventListener('click', closeVariantModal);
    }
}

function selectSize(size) {
    selectedSize = size;
    selectedColor = null;

    // Update size button styles
    document.querySelectorAll('.size-option').forEach(btn => {
        if (btn.textContent.trim() === size) {
            btn.classList.add('selected');
        } else {
            btn.classList.remove('selected');
        }
    });

    const colorSection = document.getElementById('colorSection');
    const colorOptions = document.getElementById('colorOptions');
    if (!colorSection || !colorOptions) return;

    const variants = variantsData.filter(v => {
        const variantSize = v.Size ? `${v.Size}${v.Size_Unit || ''}` : 'N/A';
        return v.Product_ID == currentProductData.productId && variantSize === size && parseInt(v.Quantity_In_Stock) > 0;
    });

    let html = '';
    variants.forEach(variant => {
        const stock = parseInt(variant.Quantity_In_Stock);
        const color = variant.Color_Name || 'N/A';
        const stockClass = stock === 0 ? 'out' : (stock <= 2 ? 'low' : '');
        const oos = stock === 0 ? 'out-of-stock' : 'add-to-cart-trigger';
        const colorData = `data-variant-id="${variant.Variant_ID}" data-color="${color.replace(/"/g, '&quot;')}" data-price="${variant.Selling_Price}" data-stock="${stock}"`;
        const stockLabel = stock === 0 ? 'Out of Stock' : (stock <= 2 ? '⚠ Low Stock' : 'In Stock');

        html += `
            <div class="color-option ${oos}" ${colorData}>
                <div class="variant-info">
                    <h4>${color}</h4>
                </div>
                <div class="variant-price">₱${parseFloat(variant.Selling_Price).toFixed(2)}</div>
                <div>
                    <span class="stock-count ${stockClass}">${stock}</span>
                    <span class="stock-label">${stockLabel}</span>
                </div>
            </div>
        `;
    });

    colorOptions.innerHTML = html;
    colorSection.style.display = 'block';

    // Bind after rendering because these variant options are created dynamically.
    colorOptions.querySelectorAll('.add-to-cart-trigger').forEach(option => {
        option.addEventListener('click', function (event) {
            event.stopPropagation();
            selectColor(
                this.getAttribute('data-variant-id'),
                this.getAttribute('data-color') || 'N/A',
                this.getAttribute('data-price'),
                this.getAttribute('data-stock')
            );
        });
    });

    setTimeout(() => colorSection.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 100);
}

function selectColor(variantId, color, price, stock) {
    selectedColor = color;

    const variantDisplay = `${selectedSize} / ${color}`;
    addToCart(variantId, currentProductData.brand, currentProductData.name, variantDisplay, parseFloat(price), parseInt(stock));
}

function closeVariantModal() {
    const modal = document.getElementById('variantModal');
    if (modal) modal.style.display = 'none';

    const productGrid = document.getElementById('productGrid');
    if (productGrid) productGrid.style.display = '';
    const emptySearchState = document.getElementById('searchEmptyState');
    if (emptySearchState) emptySearchState.style.display = 'none';

    selectedSize = null;
    selectedColor = null;
    currentProductData = null;
}

function toggleOrderType() {
    const orderTypeRadios = document.getElementsByName('order_type');
    if (orderTypeRadios) {
        orderTypeRadios.forEach(radio => {
            if (radio.checked) {
                currentOrderType = radio.value;
            }
        });
    }
    saveCartState();
}

function proceedToCheckout() {
    if (cart.length === 0) return;

    showConfirmModal(
        'Review your cart and proceed to checkout?',
        function () {
            const checkoutModal = document.getElementById('checkoutModal');
            const checkoutContent = document.getElementById('checkoutContent');
            const checkoutType = document.getElementById('checkoutOrderType');

            if (!checkoutModal || !checkoutContent || !checkoutType) return;

            const subtotal = getCartTotal();
            const discountPercentage = parseFloat(document.getElementById('discountPercentage')?.value) || 0;
            const discountFixed = parseFloat(document.getElementById('discountFixed')?.value) || 0;
            const discountFromPercent = subtotal * (discountPercentage / 100);

            const checkoutPromoBreakdown = calculatePosPromoBreakdown(cart);
            const promoDiscountTotal = checkoutPromoBreakdown.totalDiscount;

            const manualDiscount = discountFromPercent + discountFixed;
            const totalDiscount = manualDiscount + promoDiscountTotal; // COMBINED
            const netTotal = Math.max(0, subtotal - totalDiscount);

            // Exchange: compute amountToPay after applying exchange credit
            let amountToPay = netTotal;
            let exchangeDifference = 0;
            let exchangeHTML = '';
            if (typeof isExchange !== 'undefined' && isExchange) {
                exchangeDifference = netTotal - exchangeCredit;
                amountToPay = Math.max(0, exchangeDifference);

                exchangeHTML += `<div class="summary-line" style="color:#e67e22; font-weight:bold;"><span><i class="fas fa-exchange-alt"></i> Exchange Credit</span><span>-₱${exchangeCredit.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>`;

                if (exchangeDifference > 0) {
                    exchangeHTML += `<div class="receipt-line grand-total" style="background:#fff3cd; padding:10px; border-radius:6px; border-top:1px dashed #e67e22; margin-top:8px;"><span style="color:#d35400;"><i class="fas fa-coins"></i> Additional Payment</span><span style="color:#d35400;">₱${exchangeDifference.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>`;
                } else if (exchangeDifference < 0) {
                    exchangeHTML += `<div class="receipt-line grand-total" style="background:#d4edda; padding:10px; border-radius:6px; border-top:1px dashed #27ae60; margin-top:8px;"><span style="color:#155724;"><i class="fas fa-arrow-down"></i> Exchange Difference</span><span style="color:#155724;">-₱${Math.abs(exchangeDifference).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>`;
                } else {
                    exchangeHTML += `<div class="receipt-line grand-total" style="background:#e2e3e5; padding:10px; border-radius:6px; border-top:1px dashed #6c757d; margin-top:8px;"><span style="color:#383d41;"><i class="fas fa-equals"></i> Even Exchange</span><span style="color:#383d41;">₱0.00</span></div>`;
                }
            }

            // Build cart summary rows: collect normal items first, freebies separately to render at bottom
            let normalRows = '';
            let freebieRows = '';
            cart.forEach((item, index) => {
                const lineTotal = (item.price * item.quantity) || 0;
                const qtyLabel = `<span style="margin-left:8px; font-weight:700;">x${item.quantity}</span>`;
                const freebieLabel = item.is_freebie ? `<small style="color:#27ae60; font-weight:700; margin-left:6px;">(Freebies)</small>` : '';

                const promoItem = checkoutPromoBreakdown.items[index];
                const promoLabelHTML = promoItem && promoItem.promoName
                    ? `<div style="font-size:11px; color:#27ae60; font-weight:700; margin-top:4px;"><i class=\"fas fa-tag\"></i> ${promoItem.promoName} (-₱${promoItem.discount.toFixed(2)})</div>`
                    : '';

                const rowHtml = `
                    <div class="summary-row" style="display:flex; align-items:center; gap:12px;">
                        <div style="flex:1;">
                            ${item.brand} ${item.name} <small style="opacity:0.6">${item.variant_display}</small> ${freebieLabel}
                        </div>
                        <div style="width:64px; text-align:center; font-weight:700;">${qtyLabel}</div>
                        <div style="width:120px; text-align:right;">₱${lineTotal.toFixed(2)}</div>
                    </div>
                    ${promoLabelHTML}
                `;

                if (item.is_freebie) freebieRows += rowHtml; else normalRows += rowHtml;
            });

            let cartRows = normalRows;
            if (freebieRows) {
                cartRows += `<div style="margin-top:8px; padding:8px 10px; background: rgba(39,174,96,0.04); border-left:3px solid #27ae60; border-radius:6px; margin-bottom:6px; color:#27ae60; font-weight:700;">Freebies</div>` + freebieRows;
            }

            // Suggested amounts removed as per user request
            const commonLayout = `
                <div class="checkout-summary-receipt">
                    <div class="receipt-header">
                        <i class="fas fa-shopping-cart"></i>
                        <h4>${(typeof isExchange !== 'undefined' && isExchange) ? 'Exchange Summary' : 'Order Summary'}</h4>
                    </div>
                    <div class="receipt-items">
                        <div class="summary-row headers" style="display:flex; align-items:center; gap:12px; font-weight:700; color:var(--text-secondary); margin-bottom:6px;">
                            <div style="flex:1;">Product</div>
                            <div style="width:64px; text-align:center;">Qty</div>
                            <div style="width:120px; text-align:right;">Price</div>
                        </div>
                        ${cartRows}
                    </div>
                        <div class="summary-line">
                            <span>Subtotal</span>
                            <span>₱${subtotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
                        </div>
                        <!-- Promo discounts shown per item; no separate promo total displayed here -->
                        ${discountFromPercent > 0 ? `<div class="summary-line discount"><span>Added Discount (${discountPercentage}%)</span><span>-₱${discountFromPercent.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>` : ''}
                        ${discountFixed > 0 ? `<div class="summary-line discount"><span>Added Fixed Discount</span><span>-₱${discountFixed.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>` : ''}
                        <div class="summary-line discount" id="loyaltyRedemptionSummary" style="display:none;"><span>Loyalty Points Redeemed</span><span id="loyaltyRedemptionValue">-₱0.00</span></div>
                        <div class="receipt-line grand-total">
                            <span>Total</span>
                            <span id="checkoutGrandTotal">₱${netTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
                        </div>
                        ${exchangeHTML}
                    </div>
                </div>
            `;

            const customerFieldsHTML = (isOnline) => `
                        <div class="checkout-section-title">Customer Info ${!isOnline ? '(Optional)' : ''}</div>
                        
                        <div class="checkout-form-group" style="position:relative;">
                            <label>Search Existing Customer</label>
                            <input type="text" id="custSearchInput" placeholder="Type name or FB name to search..." oninput="searchCustomer(this.value)" autocomplete="off">
                            <div id="custSearchResults" class="autocomplete-results" style="position:absolute; top:100%; left:0; right:0; background:#fff; border:1px solid #ddd; border-radius:4px; max-height:200px; overflow-y:auto; z-index:1000; display:none; box-shadow: 0 4px 6px rgba(0,0,0,0.1);"></div>
                        </div>
                        
                        <input type="hidden" name="customer_id" id="custId" value="">
                        <div id="customerLoyaltyDisplay" style="display:none; margin-bottom: 15px;"></div>
                        
                        <div style="display: flex; gap: 10px;">
                            <div class="checkout-form-group" style="flex:1;">
                                <label>First Name</label>
                                <input type="text" name="first_name" id="custFirstName" placeholder="First Name" readonly ${isOnline ? 'required' : ''}>
                            </div>
                            <div class="checkout-form-group" style="flex:1;">
                                <label>Last Name</label>
                                <input type="text" name="last_name" id="custLastName" placeholder="Last Name" readonly ${isOnline ? 'required' : ''}>
                            </div>
                        </div>

                        <div style="display: flex; gap: 10px;">
                            ${isOnline ? `
                            <div class="checkout-form-group" style="flex:1;">
                                <label>Gender ${!isOnline ? '(Optional)' : ''}</label>
                                <select name="gender" id="custGender" ${isOnline ? 'required' : ''}>
                                    <option value="">Select Gender</option>
                                    <option value="Male">Male</option>
                                    <option value="Female">Female</option>
                                </select>
                            </div>
                            ` : ''}
                            <div class="checkout-form-group" style="flex:1;">
                                <label>Contact Number (Optional)</label>
                                <input type="text" name="contact_number" id="custContactNumber" placeholder="09XXXXXXXXX" readonly>
                            </div>
                        </div>

                        ${isOnline ? `
                        <div class="checkout-form-group">
                            <label>Delivery Address</label>
                            <textarea name="address" id="custAddress" placeholder="Complete address" required></textarea>
                        </div>

                        <div style="display: flex; gap: 10px;">
                            <div class="checkout-form-group" style="flex:1;">
                                <label>Facebook Name</label>
                                <input type="text" name="fb_name" id="custFBName" placeholder="FB Name" required>
                            </div>
                            <div class="checkout-form-group" style="flex:1;">
                                <label>Facebook Link (Optional)</label>
                                <input type="text" name="fb_link" id="custFBLink" placeholder="facebook.com/...">
                            </div>
                        </div>
                        ` : ''}
            `;

            if (currentOrderType === 'walk-in') {
                checkoutType.textContent = (typeof isExchange !== 'undefined' && isExchange) ? 'Exchange Transaction' : 'Walk-in Customer';
                checkoutContent.innerHTML = `
                    ${commonLayout}
                    <form id="checkoutForm">
                        <input type="hidden" name="order_type" value="walk-in">
                        <input type="hidden" name="subtotal" value="${subtotal}">
                        <input type="hidden" name="total" value="${netTotal}">
                        <input type="hidden" name="discount_amount" value="${manualDiscount}">
                        <input type="hidden" name="promo_discount" value="${promoDiscountTotal}">
                        <input type="hidden" name="discount_type" value="${discountPercentage > 0 ? 'PERCENT' : 'FIXED'}">
                        <input type="hidden" name="discount_value" value="${discountPercentage > 0 ? discountPercentage : discountFixed}">

                        ${customerFieldsHTML(false)}

                        <div class="checkout-section-title">Payment Details</div>

                        <div class="checkout-form-group">
                            <label>Payment Method</label>
                            <select name="payment_method" required onchange="toggleReferenceField(this.value)">
                                ${typeof dbPaymentMethods !== 'undefined' && dbPaymentMethods.length > 0
                        ? dbPaymentMethods.map(pm => `<option value="${pm}">${pm}</option>`).join('')
                        : `<option value="CASH">Cash</option>
                                       <option value="GCASH">GCash</option>
                                       <option value="BANK_TRANSFER">Bank Transfer</option>`
                    }
                            </select>
                        </div>

                        <div class="checkout-form-group" id="refNumGroup" style="display:none;">
                            <label>Reference Number</label>
                            <input type="text" name="reference_number" placeholder="GCash / Bank ref number">
                        </div>

                        <div class="checkout-form-group">
                            <label>Amount Paid</label>
                            <input type="number" name="amount_paid" id="amountPaid" step="any" min="0" ${amountToPay === 0 ? '' : 'required'}
                                placeholder="₱0.00" oninput="validatePaymentAmount(this, getCheckoutPayableAmount())" value="${amountToPay === 0 ? '0' : ''}" ${amountToPay === 0 ? 'readonly' : ''}>
                            ${amountToPay > 0 ? getQuickAmountSuggestionsHTML(amountToPay, false) : ''}
                        </div>

                        <div class="change-display" id="changeDisplay">
                            <div class="change-row">
                                <span><i class="fas fa-coins"></i> Change:</span>
                                <span id="changeAmount">₱0.00</span>
                            </div>
                        </div>

                        <div class="insufficient-warning" id="insufficientWarning">
                            <strong><i class="fas fa-exclamation-triangle"></i> Insufficient Payment</strong>
                            Please enter at least ₱${amountToPay.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                        </div>

                        <button type="button" class="complete-btn" onclick="completeSale()" id="completeSaleBtn" ${amountToPay === 0 ? '' : 'disabled'}>
                            <i class="fas fa-check-circle"></i> ${(typeof isExchange !== 'undefined' && isExchange) ? 'Complete Exchange' : 'Complete Sale'}
                        </button>
                    </form>
                `;
            } else {
                checkoutType.textContent = '📦 Online Order';
                checkoutContent.innerHTML = `
                    ${commonLayout}
                    <form id="checkoutForm">
                        <input type="hidden" name="order_type" value="online">
                        <input type="hidden" name="subtotal" value="${subtotal}">
                        <input type="hidden" name="total" value="${netTotal}">
                        <input type="hidden" name="discount_amount" value="${manualDiscount}">
                        <input type="hidden" name="promo_discount" value="${promoDiscountTotal}">
                        <input type="hidden" name="discount_type" value="${discountPercentage > 0 ? 'PERCENT' : 'FIXED'}">
                        <input type="hidden" name="discount_value" value="${discountPercentage > 0 ? discountPercentage : discountFixed}">

                        ${customerFieldsHTML(true)}

                        <div class="checkout-section-title">Payment Details</div>

                        <div class="checkout-form-group">
                            <label>Payment Method</label>
                            <select name="payment_method" required onchange="toggleReferenceField(this.value)">
                                <option value="GCASH"> G-Cash</option>
                                <option value="BANK_TRANSFER">BANK TRANSFER</option>
                            </select>
                        </div>
                        <div class="checkout-form-group" id="refNumGroup" style="display:block;">
                            <label>Reference Number</label>
                            <input type="text" name="reference_number" placeholder="GCash / Bank ref number">
                        </div>
                        <div class="checkout-form-group">
                            <label>Amount Paid</label>
                            <input type="number" name="amount_paid" id="amountPaid" step="any" min="0" ${amountToPay === 0 ? '' : 'required'}
                                placeholder="₱0.00" oninput="validatePaymentAmount(this, getCheckoutPayableAmount())" value="${amountToPay === 0 ? '0' : ''}" ${amountToPay === 0 ? 'readonly' : ''}>
                            ${amountToPay > 0 ? getQuickAmountSuggestionsHTML(amountToPay, true) : ''}
                        </div>

                        <div class="change-display" id="changeDisplay">
                            <div class="change-row">
                                <span><i class="fas fa-coins"></i> Change:</span>
                                <span id="changeAmount">₱0.00</span>
                            </div>
                        </div>

                        <div class="insufficient-warning" id="insufficientWarning">
                            <strong><i class="fas fa-exclamation-triangle"></i> Insufficient Payment</strong>
                            Please enter at least ₱${amountToPay.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                        </div>

                        <button type="button" class="complete-btn" onclick="completeSale()" id="completeSaleBtn" ${amountToPay === 0 ? '' : 'disabled'}>
                            <i class="fas fa-check-circle"></i> Confirm Order
                        </button>
                    </form>
                `;
            }

            checkoutModal.style.display = 'block';
        },
        { title: 'Checkout', icon: 'fa-shopping-bag', okGreen: true, okLabel: 'Proceed', okIcon: 'fa-arrow-right' }
    );
}

/**
 * Calculate the maximum realistic payment amount for Philippine denominations.
 * Allows any valid PH bill combination up to a reasonable ceiling.
 * E.g., for a ₱2,350 total, valid payments include: exact, ₱2,400 (₱100 rounding),
 * ₱2,500 (₱500 rounding), ₱3,000 (₱1,000 rounding), etc.
 */
function getMaxRealisticPayment(total) {
    // Allow up to the next ₱1,000 rounding above total, plus extra bills on top
    // This is a generous ceiling — actual validation uses getPHSuggestedAmounts()
    const maxFromDenom = Math.ceil(total / 1000) * 1000;
    // Allow at least total + 20,000 or 5x total (for large bills given for small amounts)
    return Math.max(maxFromDenom, total + 20000, total * 5);
}

/**
 * Generate all valid Philippine cash payment amounts for a given total.
 * Based on real PH currency: coins (₱1, ₱5, ₱10, ₱20) and bills (₱20, ₱50, ₱100, ₱200, ₱500, ₱1000).
 *
 * Valid amounts a customer can realistically hand over:
 *  1. Exact amount (always valid — customer can use coins/bills combo)
 *  2. Rounded up to the nearest multiple of each denomination
 *     e.g., total ₱2,785 → ₱2,800 (₱100), ₱3,000 (₱500/₱1000), ₱2,790 (₱10), etc.
 *  3. Common bill multiples above total (₱500, ₱1000, ₱2000, ₱3000, etc.)
 */
function getPHSuggestedAmounts(total) {
    const amounts = new Set();

    // 1. Exact amount is ALWAYS valid
    amounts.add(parseFloat(total.toFixed(2)));

    // 2. Round up to nearest multiple of each denomination
    const denominations = [5, 10, 20, 50, 100, 200, 500, 1000];
    denominations.forEach(denom => {
        const rounded = Math.ceil(total / denom) * denom;
        if (rounded >= total) {
            amounts.add(rounded);
        }
    });

    // 3. Common bill-based amounts above total
    //    e.g., customer might pay with 3x ₱1,000 for a ₱2,785 bill
    const billDenoms = [100, 200, 500, 1000];
    billDenoms.forEach(bill => {
        // Add 1x to 5x bill multiples that are above total
        for (let multiplier = 1; multiplier <= 20; multiplier++) {
            const amount = bill * multiplier;
            if (amount >= total && amount <= total + 20000) {
                amounts.add(amount);
            }
        }
    });

    // Sort ascending and return
    return Array.from(amounts).sort((a, b) => a - b);
}

/**
 * Sets the amount paid and calculates change.
 */
function setQuickAmount(amount, clickedBtn) {
    const input = document.getElementById('amountPaid');
    if (input) {
        input.value = amount;
        // Must use bubbles:true so the oninput attribute handler fires correctly
        input.dispatchEvent(new Event('input', { bubbles: true }));
        // Ensure the change display is calculated immediately
        const payableTotal = getCheckoutPayableAmount();
        if (payableTotal > 0) calculateChange(payableTotal);
    }
    // Highlight the selected button
    document.querySelectorAll('.quick-amount-btn').forEach(btn => btn.classList.remove('selected'));
    if (clickedBtn) clickedBtn.classList.add('selected');
}

/**
 * Returns HTML for quick amount suggestion buttons.
 * Shows common PH denomination-based amounts a customer would hand over.
 */
function getQuickAmountSuggestionsHTML(netTotal, isOnline = false) {
    let html = '<div class="quick-amounts-container">';

    // Always show exact amount
    html += `<button type="button" class="quick-amount-btn exact" data-amount="${netTotal.toFixed(2)}" onclick="setQuickAmount(${netTotal.toFixed(2)}, this)">
        <i class="fas fa-wallet"></i> Exact ₱${netTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
    </button>`;

    // Show a few useful rounded denominations (skip duplicates of exact)
    const suggestions = new Set();
    [100, 500, 1000].forEach(denom => {
        const rounded = Math.ceil(netTotal / denom) * denom;
        if (rounded > netTotal + 0.01) suggestions.add(rounded);
    });

    // Show max 3 additional buttons
    Array.from(suggestions).sort((a, b) => a - b).slice(0, 3).forEach(amt => {
        html += `<button type="button" class="quick-amount-btn" data-amount="${amt.toFixed(2)}" onclick="setQuickAmount(${amt.toFixed(2)}, this)">
            ₱${amt.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
        </button>`;
    });

    html += '</div>';
    return html;
}

function toggleReferenceField(method) {
    const refGroup = document.getElementById('refNumGroup');
    if (refGroup) {
        refGroup.style.display = (method === 'GCASH' || method === 'BANK_TRANSFER' || method === 'CREDIT_CARD') ? 'block' : 'none';
    }
}

function getCheckoutPayableAmount() {
    const form = document.getElementById('checkoutForm');
    const total = parseFloat(form?.querySelector('[name="total"]')?.value) || 0;
    const points = Math.max(0, parseInt(form?.querySelector('[name="loyalty_points"]')?.value, 10) || 0);
    const afterPoints = Math.max(0, total - points);
    return typeof isExchange !== 'undefined' && isExchange
        ? Math.max(0, afterPoints - exchangeCredit)
        : afterPoints;
}

function closeCheckoutModal() {
    const modal = document.getElementById('checkoutModal');
    if (modal) modal.style.display = 'none';
}

/**
 * Validates payment amount against Philippine denomination rules.
 */
function validatePaymentAmount(input, total) {
    let amount = parseFloat(input.value) || 0;

    // Soft cap: if way beyond reasonable, clamp it
    const hardMax = Math.max(total * 5, total + 20000);
    if (amount > hardMax) {
        input.value = hardMax.toFixed(2);
        amount = hardMax;
    }

    // Calculate change with validated amount
    calculateChange(total);
}

function calculateChange(total) {
    const input = document.getElementById('amountPaid');
    const changeDisp = document.getElementById('changeDisplay');
    const changeAmt = document.getElementById('changeAmount');
    const warnDisp = document.getElementById('insufficientWarning');
    const completeBtn = document.getElementById('completeSaleBtn');

    if (!input || !changeDisp || !changeAmt || !warnDisp || !completeBtn) return;

    const paid = parseFloat(input.value) || 0;
    const change = paid - total;

    // Reset warning style
    warnDisp.style.backgroundColor = '';
    warnDisp.style.color = '';

    if (total === 0) {
        changeDisp.style.display = 'none';
        warnDisp.style.display = 'none';
        completeBtn.disabled = false;
        return;
    }

    if (paid === 0) {
        changeDisp.style.display = 'none';
        warnDisp.style.display = 'none';
        completeBtn.disabled = true;
        return;
    }

    // ── PH CURRENCY VALIDATION ──
    const phError = validatePHPayment(paid, total);
    if (phError) {
        changeDisp.style.display = 'none';
        warnDisp.style.display = 'block';
        warnDisp.style.backgroundColor = phError.type === 'exceed' ? '#fff0f0' : '#fff3cd';
        warnDisp.style.color = phError.type === 'exceed' ? '#c0392b' : '#856404';
        warnDisp.innerHTML = phError.message;
        completeBtn.disabled = true;
        return;
    }

    // All good — show change
    changeDisp.style.display = 'block';
    changeAmt.textContent = '\u20b1' + change.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    warnDisp.style.display = 'none';
    completeBtn.disabled = false;
}

/**
 * Validates a Philippine cash payment amount.
 * Returns null if valid, or { type, message } if invalid.
 *
 * Valid amounts:
 *  - Exact total (any combination of coins/bills)
 *  - Any amount that rounds up from the total to a denomination boundary
 *    (₱5, ₱10, ₱20, ₱50, ₱100, ₱200, ₱500, ₱1000 multiples)
 *  - Any multiple of common bills (₱100, ₱200, ₱500, ₱1000) that is >= total
 */
function validatePHPayment(paid, total) {
    // 1. Insufficient payment
    if (paid < total - 0.01) {
        return {
            type: 'low',
            message: `<strong><i class="fas fa-exclamation-triangle"></i> Insufficient Payment</strong><br>` +
                `Please enter at least <strong>₱${total.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong>.`
        };
    }

    // 2. Hard maximum — prevent absurd amounts
    const hardMax = Math.max(total * 5, total + 20000);
    if (paid > hardMax + 0.01) {
        return {
            type: 'exceed',
            message: `<strong><i class="fas fa-ban"></i> Amount Too Large</strong><br>` +
                `Maximum accepted is <strong>₱${hardMax.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong>.<br>` +
                `Please use the suggested amounts or enter a realistic payment.`
        };
    }

    // 3. Validate against PH denomination list
    const validAmounts = getPHSuggestedAmounts(total);
    const isValid = validAmounts.some(a => Math.abs(a - paid) < 0.01);

    if (!isValid) {
        // Find nearest valid amounts for a helpful hint
        const above = validAmounts.find(a => a > paid + 0.01);
        const below = [...validAmounts].reverse().find(a => a < paid - 0.01);
        let hint = '';
        if (below && above) hint = `Try <strong>₱${below.toLocaleString('en-PH')}</strong> or <strong>₱${above.toLocaleString('en-PH')}</strong>.`;
        else if (above) hint = `Try <strong>₱${above.toLocaleString('en-PH')}</strong>.`;
        else if (below) hint = `Try <strong>₱${below.toLocaleString('en-PH')}</strong>.`;

        return {
            type: 'denom',
            message: `<strong><i class="fas fa-coins"></i> Invalid Payment Amount</strong><br>` +
                `₱${paid.toLocaleString('en-PH', { minimumFractionDigits: 2 })} is not a valid Philippine cash denomination for this bill.<br>` +
                `Please use the suggested amounts or enter a valid payment. ${hint}`
        };
    }

    return null; // ✔ Valid
}

function isValidDenomination(amount, total) {
    return validatePHPayment(amount, total) === null;
}

// Auto-round field on blur: snap invalid typed amount to nearest valid suggested amount
document.addEventListener('focusout', function (e) {
    if (e.target.id !== 'amountPaid') return;

    const input = e.target;
    const paid = parseFloat(input.value) || 0;
    if (paid <= 0) return;

    const payableTotal = getCheckoutPayableAmount();
    if (payableTotal <= 0) return;

    if (validatePHPayment(paid, payableTotal) !== null) {
        const validAmounts = getPHSuggestedAmounts(payableTotal);
        // Snap to the first valid amount >= what was typed, or fallback to exact
        const snapped = validAmounts.find(a => a >= paid - 0.01) || payableTotal;
        if (Math.abs(snapped - paid) > 0.01) {
            input.value = snapped.toFixed(2);
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }
}, true);

function calculateSuggestedAmounts(total) {
    const suggestions = new Set();
    suggestions.add(total); // 1. Exact amount

    // PH Logical Rounding rules:
    // 2. Next 100
    suggestions.add(Math.ceil(total / 100) * 100);
    // 3. Next 500
    suggestions.add(Math.ceil(total / 500) * 500);
    // 4. Next 1000
    suggestions.add(Math.ceil(total / 1000) * 1000);

    // Return sorted unique values that are >= total
    return Array.from(suggestions)
        .filter(a => a >= total)
        .sort((a, b) => a - b)
        .slice(0, 4);
}

async function searchCustomer(query) {
    const resultsDiv = document.getElementById('custSearchResults');
    if (!query || query.length < 2) {
        resultsDiv.style.display = 'none';
        return;
    }
    try {
        const response = await fetch(`fetch_customers.php?query=${encodeURIComponent(query)}`);
        const customers = await response.json();

        if (customers.length > 0) {
            let html = '';
            customers.forEach(c => {
                const nameInfo = c.First_Name || c.Last_Name ?
                    `${c.First_Name || ''} ${c.Last_Name || ''}`.trim() : 'Unnamed';
                const fbInfo = c.FB_Name ? `(FB: ${c.FB_Name})` : '';
                const loyaltyHTML = c.loyalty_points !== undefined ?
                    `<div style="display:inline-block; margin-top:2px; font-size:10px; font-weight:700; background: ${c.loyalty_badge_color}20; color: ${c.loyalty_badge_color}; border: 1px solid ${c.loyalty_badge_color}40; padding: 2px 6px; border-radius: 4px;">
                        <i class="fas ${c.loyalty_badge_icon}" style="margin-right:3px;"></i>${c.loyalty_badge} (${c.loyalty_points} pts)
                    </div>` : '';

                html += `
                    <div style="padding:10px; border-bottom:1px solid #eee; cursor:pointer;" 
                         onclick='selectCustomer(${JSON.stringify(c).replace(/'/g, "&apos;")})'>
                        <strong style="color:var(--text-primary);">${nameInfo}</strong> <span style="font-size:12px;color:#888;">${fbInfo}</span>
                        ${loyaltyHTML ? `<br>${loyaltyHTML}` : ''}
                        <div style="font-size:12px;color:#7f8c8d;margin-top:2px;">${c.Contact_Number || 'No Contact'} | ${c.Address || 'No Address'}</div>
                    </div>
                `;
            });
            resultsDiv.innerHTML = html;
            resultsDiv.style.display = 'block';
        } else {
            resultsDiv.style.display = 'none';
        }
    } catch (e) {
        console.error('Customer search error:', e);
    }
}

function selectCustomer(c) {
    const setVal = (id, val) => { const el = document.getElementById(id); if (el) el.value = val; };

    setVal('custId', c.Customer_ID || '');
    setVal('custFirstName', c.First_Name || '');
    setVal('custLastName', c.Last_Name || '');
    setVal('custGender', c.Gender || '');
    setVal('custContactNumber', c.Contact_Number || '');
    setVal('custAddress', c.Address || '');
    setVal('custFBName', c.FB_Name || '');
    setVal('custFBLink', c.FB_Link || '');

    setVal('custSearchInput', `${c.First_Name || ''} ${c.Last_Name || ''}`.trim());
    const searchRes = document.getElementById('custSearchResults');
    if (searchRes) searchRes.style.display = 'none';

    // Display Loyalty tag inside customer fields if we have a placeholder
    const loyaltyDisplay = document.getElementById('customerLoyaltyDisplay');
    if (loyaltyDisplay) {
        if (c.loyalty_points !== undefined && c.loyalty_badge !== undefined) {
            const availablePoints = Math.max(0, parseInt(c.loyalty_points, 10) || 0);
            const total = parseFloat(document.querySelector('#checkoutForm [name="total"]')?.value) || 0;
            const maxRedeem = Math.min(availablePoints, Math.floor(total));
            const redemptionInput = maxRedeem > 0 && !(typeof isExchange !== 'undefined' && isExchange)
                ? `<div class="checkout-form-group" style="margin-top:10px;margin-bottom:0;">
                    <label for="loyaltyPointsInput">Redeem Loyalty Points (1 point = ₱1.00)</label>
                    <input type="number" id="loyaltyPointsInput" name="loyalty_points" min="0" max="${maxRedeem}" step="1" value="0" data-previous-payable="${total}" inputmode="numeric" oninput="updateLoyaltyRedemption(this)">
                    <small style="display:block;margin-top:4px;color:var(--text-secondary);">Available: ${availablePoints} points. Maximum for this sale: ${maxRedeem} points.</small>
                </div>`
                : '';
            loyaltyDisplay.innerHTML = `
                <div style="display:flex; align-items:center; gap:8px; padding: 10px; background: ${c.loyalty_badge_color}15; border: 1px dashed ${c.loyalty_badge_color}50; border-radius: 8px; margin-top: 10px;">
                    <div style="width: 32px; height: 32px; border-radius: 50%; background: ${c.loyalty_badge_color}; color: white; display: flex; align-items: center; justify-content: center; font-size: 14px;">
                        <i class="fas ${c.loyalty_badge_icon}"></i>
                    </div>
                    <div>
                        <div style="font-weight: 700; font-size: 13px; color: var(--text-primary); line-height: 1.2;">${c.loyalty_badge} Member</div>
                        <div style="font-size: 11px; color: var(--text-secondary);"><strong style="color: ${c.loyalty_badge_color};">${c.loyalty_points}</strong> Loyalty Points</div>
                    </div>
                </div>
                ${redemptionInput}
            `;
            loyaltyDisplay.style.display = 'block';
        } else {
            loyaltyDisplay.style.display = 'none';
        }
    }
}

function updateLoyaltyRedemption(input) {
    const form = document.getElementById('checkoutForm');
    const total = parseFloat(form?.querySelector('[name="total"]')?.value) || 0;
    const maxPoints = Math.min(parseInt(input.max, 10) || 0, Math.floor(total));
    const points = Math.min(maxPoints, Math.max(0, parseInt(input.value, 10) || 0));
    input.value = String(points);

    const payable = Math.max(0, total - points);
    const oldPayable = parseFloat(input.dataset.previousPayable);
    const amountInput = document.getElementById('amountPaid');
    if (amountInput) {
        if (payable <= 0) {
            amountInput.value = '0';
            amountInput.removeAttribute('required');
            amountInput.readOnly = true;
        } else {
            amountInput.setAttribute('required', '');
            amountInput.readOnly = false;
            if (Number.isFinite(oldPayable) && Math.abs((parseFloat(amountInput.value) || 0) - oldPayable) < 0.01) {
                amountInput.value = payable.toFixed(2);
            }
        }
    }
    input.dataset.previousPayable = String(payable);

    const redeemedRow = document.getElementById('loyaltyRedemptionSummary');
    const redeemedValue = document.getElementById('loyaltyRedemptionValue');
    const grandTotal = document.getElementById('checkoutGrandTotal');
    if (redeemedRow) redeemedRow.style.display = points > 0 ? 'flex' : 'none';
    if (redeemedValue) redeemedValue.textContent = '-₱' + points.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    if (grandTotal) grandTotal.textContent = '₱' + payable.toLocaleString('en-PH', { minimumFractionDigits: 2 });

    const quickAmounts = document.querySelector('.quick-amounts-container');
    if (quickAmounts) {
        const isOnline = form?.querySelector('[name="order_type"]')?.value === 'online';
        quickAmounts.outerHTML = payable > 0 ? getQuickAmountSuggestionsHTML(payable, isOnline) : '';
    }
    calculateChange(payable);
}

function completeSale() {
    const confirmMsg = (typeof isExchange !== 'undefined' && isExchange)
        ? "Are you sure you want to complete this exchange?"
        : "Are you sure you want to complete this order?";

    showConfirmModal(confirmMsg, function () {
        const form = document.getElementById('checkoutForm');
        if (!form) return;

        const formData = new FormData(form);
        const cartSubtotal = parseFloat(formData.get('subtotal')) || 0;
        const netTotal = parseFloat(formData.get('total')) || 0;
        const amountPaid = parseFloat(formData.get('amount_paid')) || 0;
        const loyaltyPointsUsed = Math.max(0, parseInt(formData.get('loyalty_points'), 10) || 0);
        const loyaltyDiscount = Math.min(loyaltyPointsUsed, Math.floor(netTotal));

        // Determine what the customer actually needs to pay
        let actualToPay = Math.max(0, netTotal - loyaltyDiscount);
        let exchDiff = 0;
        if (typeof isExchange !== 'undefined' && isExchange) {
            exchDiff = netTotal - exchangeCredit;
            actualToPay = Math.max(0, exchDiff);
        }

        // ── PH CURRENCY VALIDATION ── (only if there's something to pay)
        if (actualToPay > 0) {
            const phError = validatePHPayment(amountPaid, actualToPay);
            if (phError) {
                const tmp = document.createElement('div');
                tmp.innerHTML = phError.message;
                alert(tmp.textContent || tmp.innerText);
                return;
            }
        }

        // Sanity check: unusually large payment (only when customer pays)
        if (actualToPay > 0) {
            const change = amountPaid - actualToPay;
            if (change > 10000 || amountPaid > (actualToPay * 5)) {
                if (!confirm(`Warning: The amount paid (₱${amountPaid.toLocaleString()}) results in change of ₱${change.toLocaleString()}. Is this correct?`)) {
                    return;
                }
            }
        }

        const requiredFields = form.querySelectorAll('[required]');
        let isValid = true;
        requiredFields.forEach(field => {
            if (!field.value.trim()) {
                isValid = false;
                field.style.borderColor = '#e74c3c';
            } else {
                field.style.borderColor = '#e0e0e0';
            }
        });

        if (!isValid) {
            alert('Please fill in all required fields!');
            return;
        }

        // FIX 1: Explicitly map cart so PHP always receives the 'name' key
        const cartForSubmit = cart.map(item => ({
            variant_id: item.variant_id,
            name: item.name,
            brand: item.brand,
            variant_display: item.variant_display,
            price: item.price,
            quantity: item.quantity
        }));

        const discountPercentage = parseFloat(document.getElementById('discountPercentage')?.value) || 0;
        const discountFixed = parseFloat(document.getElementById('discountFixed')?.value) || 0;
        const discountType = discountPercentage > 0 ? 'PERCENT' : 'FIXED';
        const discountValue = discountPercentage > 0 ? discountPercentage : discountFixed;
        const discountAmount = parseFloat(formData.get('discount_amount')) || 0;

        const saleData = {
            complete_sale: '1',
            order_type: formData.get('order_type'),
            subtotal: cartSubtotal.toFixed(2), // Subtotal
            discount_value: discountValue,
            discount_type: discountType,
            discount_amount: discountAmount,
            total: netTotal.toFixed(2), // Total
            loyalty_points: loyaltyDiscount,
            amount_paid: amountPaid.toFixed(2),
            payment_method: formData.get('payment_method'),
            reference_number: formData.get('reference_number') || '',
            cart_data: JSON.stringify(cartForSubmit)
        };

        // ── EXCHANGE FIELDS ──
        if (typeof isExchange !== 'undefined' && isExchange) {
            saleData.is_exchange = '1';
            saleData.exchange_item_id = exchangeItemId;
            saleData.exchange_credit = exchangeCredit;
            saleData.exchange_difference = exchDiff.toFixed(2);
        }

        const custId = formData.get('customer_id');
        if (custId) saleData.customer_id = custId;

        saleData.customer_data = JSON.stringify({
            first_name: formData.get('first_name') || '',
            last_name: formData.get('last_name') || '',
            gender: formData.get('gender') || '',
            contact: formData.get('contact_number') || '',
            address: formData.get('address') || '',
            fb_name: formData.get('fb_name') || '',
            fb_link: formData.get('fb_link') || ''
        });

        const submitForm = document.createElement('form');
        submitForm.method = 'POST';
        submitForm.action = 'POS.php';

        Object.keys(saleData).forEach(key => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = key;
            input.value = saleData[key];
            submitForm.appendChild(input);
        });

        document.body.appendChild(submitForm);
        submitForm.submit();
    });
}


function filterCategory(categoryId, btnEl) {
    document.querySelectorAll('.cat-tab').forEach(btn => btn.classList.remove('active'));
    if (btnEl) btnEl.classList.add('active');

    document.querySelectorAll('.product-card-v2').forEach(card => {
        card.style.display = (categoryId === 'all' || card.getAttribute('data-category-id') == categoryId)
            ? 'flex'
            : 'none';
    });
}

/**
 * Utility: Show Toast Alert
 */
function showSuccessAlert(msg) {
    const alert = document.createElement('div');
    alert.className = 'pos-alert success';
    alert.innerHTML = `<i class="fas fa-check-circle"></i> ${msg}`;
    document.body.appendChild(alert);
    setTimeout(() => {
        alert.style.opacity = '0';
        setTimeout(() => alert.remove(), 500);
    }, 4000);
}

function showWarningAlert(msg) {
    const alert = document.createElement('div');
    alert.className = 'pos-alert warning';
    alert.innerHTML = `<i class="fas fa-exclamation-triangle"></i> ${msg}`;
    document.body.appendChild(alert);
    setTimeout(() => {
        alert.style.opacity = '0';
        setTimeout(() => alert.remove(), 500);
    }, 4000);
}

// ============================================
// UNIFIED DOM CONTENT LOADED
// ============================================

document.addEventListener('DOMContentLoaded', function () {
    // Highlight active nav item
    const currentPage = window.location.pathname.split('/').pop();
    document.querySelectorAll('.nav-item').forEach(item => {
        if (item.getAttribute('href') === currentPage) {
            item.classList.add('active');
        }
    });

    // Auto-print receipt if ready
    if (window.posReceiptReady) {
        window.print();
        // Redirect back to POS after printing or canceling the print dialog
        window.addEventListener('afterprint', () => {
            window.location.href = 'POS.php';
        });
    }

    // Auto-dismiss alerts after 6s
    document.querySelectorAll('.alert, .pos-alert').forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'opacity 0.5s';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 500);
        }, 6000);
    });

    // Product search (POS page - V2)
    const searchBox = document.getElementById('searchBox');
    if (searchBox) {
        // Create global update function to combine search strings and category filters
        window.updateProductGridDisplay = function () {
            const term = searchBox.value.toLowerCase().trim();
            const productCards = document.querySelectorAll('.product-card-v2');
            const activeCatBtn = document.querySelector('.cat-tab.active');
            const activeCat = activeCatBtn ? activeCatBtn.getAttribute('data-category') : 'all';
            let visibleCount = 0;

            productCards.forEach(card => {
                const brand = (card.getAttribute('data-brand') || '').toLowerCase();
                const name = (card.getAttribute('data-name') || '').toLowerCase();
                const sku = (card.getAttribute('data-sku') || '').toLowerCase();
                const barcode = (card.getAttribute('data-barcode') || '').toLowerCase();
                const catName = (card.getAttribute('data-category-name') || '').toLowerCase();
                const sizes = (card.getAttribute('data-sizes') || '').toLowerCase();
                const cardCatId = card.getAttribute('data-category-id');

                const matchesSearch = !term || brand.includes(term) || name.includes(term) || sku.includes(term) || barcode.includes(term) || catName.includes(term) || sizes.includes(term);
                const matchesCat = (activeCat === 'all' || activeCat == cardCatId);

                card.style.display = (matchesSearch && matchesCat) ? 'flex' : 'none';
                if (matchesSearch && matchesCat) {
                    visibleCount++;
                }
            });

            const emptySearchState = document.getElementById('searchEmptyState');
            if (emptySearchState) {
                emptySearchState.style.display = (visibleCount === 0 && productCards.length > 0) ? 'flex' : 'none';
            }
        };

        const BARCODE_SEARCH_PATTERN = /^[0-9]{6,30}$/;
        let barcodeSearchTimer = null;
        let barcodeSearchActive = false;

        function setBarcodeSearchMode(active) {
            barcodeSearchActive = active;
            const productGrid = document.getElementById('productGrid');
            const emptySearchState = document.getElementById('searchEmptyState');
            if (productGrid) productGrid.style.display = active ? 'none' : '';
            if (emptySearchState) emptySearchState.style.display = 'none';
        }

        function isBarcodeSearchTerm(term) {
            return BARCODE_SEARCH_PATTERN.test(term);
        }

        async function lookupBarcodeAndOpenModal(barcode) {
            try {
                const response = await fetch('fetch_product_by_barcode.php?barcode=' + encodeURIComponent(barcode));
                const data = await response.json();
                if (data.product) {
                    setBarcodeSearchMode(true);
                    openBarcodeVariantModal(data.product);
                    return data.success;
                }
            } catch (err) {
                console.error('Barcode lookup failed', err);
            }
            setBarcodeSearchMode(false);
            updateProductGridDisplay();
            return false;
        }

        async function handleSearchBoxInput() {
            const term = (searchBox.value || '').toLowerCase().trim();
            if (!term) {
                setBarcodeSearchMode(false);
                updateProductGridDisplay();
                return;
            }

            const digitsOnly = term.replace(/\s+/g, '');
            if (isBarcodeSearchTerm(digitsOnly)) {
                const opened = await lookupBarcodeAndOpenModal(digitsOnly);
                if (opened) {
                    return;
                }
            }

            setBarcodeSearchMode(false);
            updateProductGridDisplay();
        }

        searchBox.addEventListener('input', function () {
            if (barcodeSearchTimer) {
                clearTimeout(barcodeSearchTimer);
            }
            barcodeSearchTimer = setTimeout(handleSearchBoxInput, 200);
        });

        searchBox.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (barcodeSearchTimer) {
                    clearTimeout(barcodeSearchTimer);
                }
                handleSearchBoxInput();
            }
        });

        // Focus search on F2
        document.addEventListener('keydown', function (e) {
            if (e.key === 'F2') {
                e.preventDefault();
                searchBox.focus();
                searchBox.select();
            }
        });
    }

    const categorySelect = document.getElementById('pos_category_filter');
    if (categorySelect) {
        categorySelect.addEventListener('change', function () {
            const selectedCategory = categorySelect.value === 'all'
                ? ''
                : categorySelect.options[categorySelect.selectedIndex].textContent.trim().toLowerCase();

            document.querySelectorAll('#productGrid .product-card-v2').forEach(card => {
                const cardCategory = (card.getAttribute('data-category-name') || '').trim().toLowerCase();
                card.style.display = !selectedCategory || cardCategory === selectedCategory ? 'flex' : 'none';
            });
        });
    }

    // ── POS Keyboard Shortcuts ──
    document.addEventListener('keydown', function (e) {
        // F9 = Clear Cart
        if (e.key === 'F9') {
            e.preventDefault();
            clearCart();
        }
        // F12 = Checkout
        if (e.key === 'F12') {
            e.preventDefault();
            const checkoutBtn = document.getElementById('checkoutBtn');
            if (checkoutBtn && !checkoutBtn.disabled) proceedToCheckout();
        }
        // Escape = close any open modal
        if (e.key === 'Escape') {
            closeVariantModal();
            closeCheckoutModal();
            const confirmModal = document.getElementById('customConfirmModal');
            if (confirmModal) confirmModal.style.display = 'none';
        }
    });

    // Adjust form validation (Inventory page)
    const adjustForm = document.getElementById('adjustForm');
    if (adjustForm) {
        adjustForm.addEventListener('submit', function (e) {
            const quantity = parseInt(adjustForm.querySelector('[name="quantity"]').value);
            const adjustmentType = adjustForm.querySelector('[name="adjustment_type"]').value;
            const currentStock = parseInt(document.getElementById('current_stock').value);

            if (quantity < 0) {
                alert('Quantity cannot be negative!');
                e.preventDefault();
                return false;
            }
            if (adjustmentType === 'remove' && quantity > currentStock) {
                if (!confirm(`Removing ${quantity} from stock of ${currentStock} — result: ${currentStock - quantity}. Continue?`)) {
                    e.preventDefault();
                    return false;
                }
            }
            if (quantity > 100) {
                if (!confirm(`Adjusting by ${quantity} units. Is this correct?`)) {
                    e.preventDefault();
                    return false;
                }
            }
        });
    }

    // ── POS V2 Event Delegation ──
    const productGrid = document.getElementById('productGrid');
    if (productGrid) {
        productGrid.addEventListener('click', function (e) {
            const card = e.target.closest('.product-card-v2');
            if (card) {
                const id = card.getAttribute('data-product-id');
                const brand = card.getAttribute('data-brand');
                const name = card.getAttribute('data-name');
                if (id) {
                    // Check if we're searching by barcode (guard: the legacy
                    // product search box does not exist on all POS layouts)
                    const searchTerm = ((searchBox && searchBox.value) || '').toLowerCase().trim();
                    let preSelectVariantId = null;

                    if (searchTerm) {
                        // Find if any variant in this product has the matching barcode
                        const matchingVariant = variantsData.find(v =>
                            v.Product_ID == id && v.Barcode && v.Barcode.toLowerCase().includes(searchTerm)
                        );
                        if (matchingVariant) {
                            preSelectVariantId = matchingVariant.Variant_ID;
                        }
                    }

                    openVariantModal(id, brand, name, preSelectVariantId);
                }
            }
        });
    }

    const categoryTabs = document.querySelector('.category-tabs-v2');
    if (categoryTabs) {
        categoryTabs.addEventListener('click', function (e) {
            const btn = e.target.closest('.cat-tab');
            if (btn) {
                document.querySelectorAll('.cat-tab').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                if (typeof window.updateProductGridDisplay === 'function') {
                    window.updateProductGridDisplay();
                }
            }
        });
    }

    const clearCartBtn = document.getElementById('clearCartBtn');
    if (clearCartBtn) {
        clearCartBtn.addEventListener('click', clearCart);
    }

    document.querySelectorAll('input[name="order_type"]').forEach(radio => {
        radio.addEventListener('change', toggleOrderType);
    });

    // Close buttons for modals
    document.addEventListener('click', function (e) {
        if (e.target.classList.contains('close')) {
            const modal = e.target.closest('.modal');
            if (!modal) return;
            if (modal.id === 'variantModal') closeVariantModal();
            else if (modal.id === 'checkoutModal') closeCheckoutModal();
            else modal.style.display = 'none';
        }
    });

    const checkoutBtn = document.getElementById('checkoutBtn');
    if (checkoutBtn) {
        checkoutBtn.addEventListener('click', proceedToCheckout);
    }

    // Variant modal size/color selection (delegated)
    const variantOptions = document.getElementById('variantOptions');
    if (variantOptions) {
        variantOptions.addEventListener('click', function (e) {
            const sizeOption = e.target.closest('.size-option');
            if (sizeOption) {
                const size = sizeOption.getAttribute('data-size');
                if (size) selectSize(size);
                return;
            }

            const colorOption = e.target.closest('.color-option');
            if (colorOption && colorOption.classList.contains('add-to-cart-trigger')) {
                const vid = colorOption.getAttribute('data-variant-id');
                const color = colorOption.getAttribute('data-color');
                const price = colorOption.getAttribute('data-price');
                const stock = colorOption.getAttribute('data-stock');
                if (vid) selectColor(vid, color, price, stock);
            }
        });
    }

    // Cart controls (delegated)
    const cartContainer = document.getElementById('cartContainer');
    if (cartContainer) {
        cartContainer.addEventListener('click', function (e) {
            const btn = e.target.closest('button');
            if (!btn) return;

            const action = btn.getAttribute('data-action');
            const index = parseInt(btn.getAttribute('data-index'));

            if (isNaN(index)) return;

            if (action === 'increase') increaseQuantity(index);
            else if (action === 'decrease') decreaseQuantity(index);
            else if (action === 'remove') removeFromCart(index);
        });
    }

    // Initial alert dismissal
    document.querySelectorAll('.pos-alert').forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'opacity 0.5s';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 500);
        }, 6000);
    });

    updateCart();

    // POS Main Tabs
    const posMainTabs = document.querySelector('.pos-main-tabs');
    if (posMainTabs) {
        posMainTabs.addEventListener('click', function (e) {
            const btn = e.target.closest('.pos-main-tab');
            if (btn) {
                document.querySelectorAll('.pos-main-tab').forEach(t => t.classList.remove('active'));
                btn.classList.add('active');

                document.querySelectorAll('.pos-tab-content-area').forEach(c => c.style.display = 'none');
                const target = btn.getAttribute('data-target');
                if (target) {
                    document.getElementById(target).style.display = 'block';
                }
            }
        });
    }
});

function openAddProductModal() {
    var modal = document.getElementById('inventoryAddProductModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
        var tbody = document.getElementById('variantTableBody');
        if (tbody && tbody.children.length === 0 && typeof addVariantRow === 'function') {
            addVariantRow();
        }
    }
}
window.openAddProductModal = openAddProductModal;

// ============================================
// UNIFIED WINDOW CLICK HANDLER
// ============================================

window.onclick = function (event) {
    const addModal = document.getElementById('addModal');
    const editModal = document.getElementById('editModal');
    const variantModal = document.getElementById('variantModal');
    const checkoutModal = document.getElementById('checkoutModal');
    const adjustModal = document.getElementById('adjustModal');
    const addProductModal = document.getElementById('inventoryAddProductModal');
    const promoModal = document.getElementById('promoModal');
    const historyModal = document.getElementById('historyModal');

    if (addModal && event.target == addModal) {
        closeAddModal();
    }
    if (editModal && event.target == editModal) {
        closeEditModal();
    }
    if (variantModal && event.target === variantModal) {
        closeVariantModal();
    }
    if (checkoutModal && event.target === checkoutModal) {
        closeCheckoutModal();
    }
    if (adjustModal && event.target == adjustModal) {
        closeAdjustModal();
    }
    if (addProductModal && event.target == addProductModal && typeof closeAddProductModal === 'function') {
        closeAddProductModal();
    }
    if (promoModal && event.target == promoModal && typeof closePromoModal === 'function') {
        closePromoModal();
    }
    if (historyModal && event.target == historyModal && typeof closeHistoryModal === 'function') {
        closeHistoryModal();
    }
}



// ============================================
// Reports Page Functionality
// ============================================


/**
 * Export table to Excel format
 */
function exportToExcel() {
    const table = document.getElementById('reportTable');

    if (!table) {
        alert('No data available to export');
        return;
    }

    // Get report title from page
    const reportTitle = document.querySelector('.report-header h1')?.textContent || 'Report';
    const dateRange = document.querySelector('.report-header p:last-child')?.textContent || '';

    // Create a workbook
    let html = '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
    html += '<head>';
    html += '<meta charset="UTF-8">';
    html += '<xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>';
    html += '<x:Name>' + reportTitle + '</x:Name>';
    html += '<x:WorksheetOptions><x:Print><x:ValidPrinterInfo/></x:Print></x:WorksheetOptions>';
    html += '</x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml>';
    html += '</head>';
    html += '<body>';

    // Add header information
    html += '<h2>' + reportTitle + '</h2>';
    html += '<p>' + dateRange + '</p>';
    html += '<br/>';

    // Add summary if exists
    const summaryGrid = document.querySelector('.summary-grid');
    if (summaryGrid) {
        html += '<h3>Summary</h3>';
        html += '<table border="1">';
        const summaryBoxes = summaryGrid.querySelectorAll('.summary-box');
        summaryBoxes.forEach(box => {
            const label = box.querySelector('h4')?.textContent || '';
            const value = box.querySelector('.value')?.textContent || '';
            html += '<tr><td><strong>' + label + '</strong></td><td>' + value + '</td></tr>';
        });
        html += '</table><br/><br/>';
    }

    // Clone the table and clean it
    const clonedTable = table.cloneNode(true);

    // Remove any buttons or action columns
    const actionCells = clonedTable.querySelectorAll('.action-buttons, .actions');
    actionCells.forEach(cell => cell.remove());

    // Add the table
    html += clonedTable.outerHTML;
    html += '</body></html>';

    // Create download link
    const blob = new Blob([html], { type: 'application/vnd.ms-excel' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');

    // Generate filename with date
    const date = new Date().toISOString().split('T')[0];
    const filename = reportTitle.replace(/\s+/g, '_') + '_' + date + '.xls';

    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
}

/**
 * Enhanced print function with better formatting
 */
function printReport() {
    window.print();
}

/**
 * Format currency values
 */
function formatCurrency(amount) {
    return '₱' + parseFloat(amount).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

/**
 * Format number with commas
 */
function formatNumber(number) {
    return parseFloat(number).toLocaleString('en-PH');
}

/**
 * Quick date range presets
 */
function setDateRange(range) {
    const dateFrom = document.querySelector('input[name="date_from"]');
    const dateTo = document.querySelector('input[name="date_to"]');

    if (!dateFrom || !dateTo) return;

    const today = new Date();
    const from = new Date();

    switch (range) {
        case 'today':
            from.setDate(today.getDate());
            break;
        case 'yesterday':
            from.setDate(today.getDate() - 1);
            today.setDate(today.getDate() - 1);
            break;
        case 'week':
            from.setDate(today.getDate() - 7);
            break;
        case 'month':
            from.setMonth(today.getMonth() - 1);
            break;
        case 'this_month':
            from.setDate(1);
            break;
        case 'last_month':
            from.setMonth(today.getMonth() - 1);
            from.setDate(1);
            const lastMonth = new Date(today.getFullYear(), today.getMonth(), 0);
            dateTo.value = formatDate(lastMonth);
            break;
        case 'quarter':
            from.setMonth(today.getMonth() - 3);
            break;
        case 'year':
            from.setFullYear(today.getFullYear() - 1);
            break;
    }

    dateFrom.value = formatDate(from);
    if (range !== 'last_month') {
        dateTo.value = formatDate(today);
    }
}

/**
 * Format date to YYYY-MM-DD
 */
function formatDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

/**
 * Initialize table sorting (optional enhancement)
 */
function initTableSort() {
    const table = document.getElementById('reportTable');
    if (!table) return;

    const headers = table.querySelectorAll('th');
    headers.forEach((header, index) => {
        header.style.cursor = 'pointer';
        header.addEventListener('click', () => sortTable(index));
    });
}

/**
 * Sort table by column
 */
function sortTable(columnIndex) {
    const table = document.getElementById('reportTable');
    const tbody = table.querySelector('tbody');
    const rows = Array.from(tbody.querySelectorAll('tr'));

    // Determine sort direction
    const currentDirection = table.dataset.sortDirection || 'asc';
    const newDirection = currentDirection === 'asc' ? 'desc' : 'asc';

    // Sort rows
    rows.sort((a, b) => {
        const aValue = a.cells[columnIndex]?.textContent.trim() || '';
        const bValue = b.cells[columnIndex]?.textContent.trim() || '';

        // Try to parse as number
        const aNum = parseFloat(aValue.replace(/[₱,]/g, ''));
        const bNum = parseFloat(bValue.replace(/[₱,]/g, ''));

        if (!isNaN(aNum) && !isNaN(bNum)) {
            return newDirection === 'asc' ? aNum - bNum : bNum - aNum;
        }

        // String comparison
        return newDirection === 'asc'
            ? aValue.localeCompare(bValue)
            : bValue.localeCompare(aValue);
    });

    // Update table
    rows.forEach(row => tbody.appendChild(row));
    table.dataset.sortDirection = newDirection;

    // Update header indicators
    const headers = table.querySelectorAll('th');
    headers.forEach((header, idx) => {
        header.classList.remove('sort-asc', 'sort-desc');
        if (idx === columnIndex) {
            header.classList.add('sort-' + newDirection);
        }
    });
}

/**
 * Search/Filter table rows
 */
function filterTable(searchTerm) {
    const table = document.getElementById('reportTable');
    if (!table) return;

    const tbody = table.querySelector('tbody');
    const rows = tbody.querySelectorAll('tr');

    searchTerm = searchTerm.toLowerCase();

    rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(searchTerm) ? '' : 'none';
    });
}

/**
 * Calculate and display totals for numeric columns
 */
function calculateColumnTotals() {
    const table = document.getElementById('reportTable');
    if (!table) return;

    const tbody = table.querySelector('tbody');
    const rows = tbody.querySelectorAll('tr:not([style*="display: none"])');
    const headers = table.querySelectorAll('th');

    const totals = {};

    rows.forEach(row => {
        const cells = row.querySelectorAll('td');
        cells.forEach((cell, index) => {
            const text = cell.textContent.trim();
            const value = parseFloat(text.replace(/[₱,]/g, ''));

            if (!isNaN(value)) {
                totals[index] = (totals[index] || 0) + value;
            }
        });
    });

    return totals;
}

/**
 * Add quick date range buttons
 */
function addDateRangeButtons() {
    const filters = document.querySelector('.filters');
    if (!filters) return;

    const buttonContainer = document.createElement('div');
    buttonContainer.className = 'date-range-buttons';
    buttonContainer.style.cssText = 'display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px;';

    const ranges = [
        { label: 'Today', value: 'today' },
        { label: 'This Week', value: 'week' },
        { label: 'This Month', value: 'this_month' },
        { label: 'Last Month', value: 'last_month' },
        { label: 'This Quarter', value: 'quarter' }
    ];

    ranges.forEach(range => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = range.label;
        btn.className = 'btn-outline';
        btn.style.cssText = 'padding: 6px 12px; font-size: 12px; border: 1px solid #ddd; background: white; border-radius: 4px; cursor: pointer;';
        btn.onclick = () => setDateRange(range.value);
        buttonContainer.appendChild(btn);
    });

    filters.parentNode.insertBefore(buttonContainer, filters.nextSibling);
}

/**
 * Highlight rows based on conditions (e.g., low stock alerts)
 */
function highlightAlerts() {
    const table = document.getElementById('reportTable');
    if (!table) return;

    const rows = table.querySelectorAll('tbody tr');

    rows.forEach(row => {
        const stockBadge = row.querySelector('.stock-out');
        if (stockBadge) {
            row.style.backgroundColor = '#fff5f5';
        }
    });
}

/**
 * Auto-refresh data (optional)
 */
function enableAutoRefresh(intervalMinutes = 5) {
    setInterval(() => {
        location.reload();
    }, intervalMinutes * 60 * 1000);
}

/**
 * Initialize all features on page load
 */
document.addEventListener('DOMContentLoaded', function () {
    // Uncomment features you want to enable
    // initTableSort();
    // addDateRangeButtons();
    highlightAlerts();

    // Add keyboard shortcuts
    document.addEventListener('keydown', function (e) {
        // Ctrl/Cmd + P for print
        if ((e.ctrlKey || e.metaKey) && e.key === 'p') {
            e.preventDefault();
            printReport();
        }

        // Ctrl/Cmd + E for export
        if ((e.ctrlKey || e.metaKey) && e.key === 'e') {
            e.preventDefault();
            exportToExcel();
        }
    });

    console.log('Reports page initialized');
});

/**
 * Show loading state
 */
function showLoading() {
    const overlay = document.createElement('div');
    overlay.id = 'loading-overlay';
    overlay.innerHTML = '<div class="spinner"></div><p>Generating report...</p>';
    overlay.style.cssText = `
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0,0,0,0.7);
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        z-index: 9999;
        color: white;
    `;
    document.body.appendChild(overlay);
}

/**
 * Hide loading state
 */
function hideLoading() {
    const overlay = document.getElementById('loading-overlay');
    if (overlay) {
        overlay.remove();
    }
}



/*==========================-==============*/
// Purchase Orders JavaScript Functionality
/*==========================-==============*/
/*==========================================*/
// Purchase Orders JavaScript Functionality
/*==========================================*/
function showPOModalError(msg) {
    const errDiv = document.getElementById('po_modal_error');
    if (errDiv) {
        errDiv.textContent = msg;
        errDiv.style.display = 'block';
        const modalContent = errDiv.closest('.modal-content');
        if (modalContent) {
            modalContent.scrollTop = 0;
        }
    } else {
        alert(msg);
    }
}

function clearPOModalError() {
    const errDiv = document.getElementById('po_modal_error');
    if (errDiv) {
        errDiv.style.display = 'none';
        errDiv.textContent = '';
    }
}

function openRequestModal() {
    clearPOModalError();
    document.getElementById('requestModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
    renderPOCart();
}

/**
 * Close Request PO Modal
 */
function closeRequestModal() {
    document.getElementById('requestModal').style.display = 'none';
    document.body.style.overflow = 'auto';
    clearPOModalError();
    // Clear the cart when modal is closed, or keep it if user might reopen
    // For now, let's keep it, but clear form fields if any were used for single item add
    // poCart = []; // Uncomment to clear cart on close
}

/**
 * Quick Request PO from low stock alert
 */
function quickRequestPO(variantId, productName, costPrice) {
    openRequestModal();

    // Pre-fill the form
    const variantSelect = document.getElementById('variant_select');

    if (variantSelect) {
        variantSelect.value = variantId;
        updateCostPrice(); // This will set the cost price
    }

    // Scroll to top of modal
    const modalContent = document.querySelector('#requestModal .modal-content');
    if (modalContent) {
        modalContent.scrollTop = 0;
    }
}

/**
 * Update cost price when variant is selected
 */
function updateCostPrice() {
    const select = document.getElementById('variant_select');
    if (!select) return;

    const selectedOption = select.options[select.selectedIndex];
    const costPriceInput = document.getElementById('cost_price');

    if (selectedOption && selectedOption.value) {
        const costPrice = selectedOption.getAttribute('data-cost');
        if (costPrice && costPriceInput) {
            costPriceInput.value = parseFloat(costPrice).toFixed(2);
        }
    } else {
        if (costPriceInput) {
            costPriceInput.value = '';
        }
    }

    // Update total cost if quantity is set
    updateTotalCost();
}

function resetPOCart() {
    poCart = [];
    renderPOCart();
}

/**
 * Generic Password Confirm Variables
 */
let targetFormForPassword = null;

function openPasswordConfirmModal(formId, message, actionType, itemDetails = '') {
    targetFormForPassword = formId;
    pendingActionType = actionType;
    pendingItemDetails = itemDetails;
    document.getElementById('password_confirm_message').innerHTML = message;
    document.getElementById('generic_auth_password').value = '';

    const reasonGroup = document.getElementById('password_confirm_reason_group');
    const reasonInput = document.getElementById('password_confirm_reason');
    if (reasonGroup) {
        if (actionType === 'reject' || actionType === 'void') {
            reasonGroup.style.display = 'block';
            if (reasonInput) reasonInput.value = '';
        } else {
            reasonGroup.style.display = 'none';
        }
    }

    document.getElementById('passwordConfirmModal').style.display = 'block';
    document.body.style.overflow = 'hidden';

    // Theme the confirm button based on action type
    const confirmBtn = document.getElementById('passwordConfirmBtn');
    if (confirmBtn) {
        confirmBtn.className = 'btn btn-primary'; // Standard plain style
        confirmBtn.style.backgroundColor = '#2c3e50';
        confirmBtn.style.borderColor = '#2c3e50';

        if (actionType === 'danger' || actionType === 'delete') {
            confirmBtn.innerHTML = '<i class="fas fa-check-circle"></i> Confirm';
        } else if (actionType === 'warning' || actionType === 'cancel') {
            confirmBtn.innerHTML = '<i class="fas fa-check-circle"></i> Confirm Cancellation';
        } else if (actionType === 'reject') {
            confirmBtn.innerHTML = '<i class="fas fa-times-circle"></i> Confirm Rejection';
        } else {
            confirmBtn.innerHTML = '<i class="fas fa-check-circle"></i> Confirm';
        }
    }

    const headerIcon = document.getElementById('passwordConfirmIcon');
    const msgPanel = document.getElementById('password_confirm_message');
    if (headerIcon) {
        if (actionType === 'danger' || actionType === 'delete') {
            headerIcon.style.display = 'inline-block';
            headerIcon.className = 'fas fa-exclamation-triangle';
            headerIcon.style.color = '#e74c3c';
            if (msgPanel) msgPanel.style.borderLeftColor = '#e74c3c';
        } else if (actionType === 'warning' || actionType === 'cancel') {
            headerIcon.style.display = 'inline-block';
            headerIcon.className = 'fas fa-ban';
            headerIcon.style.color = '#f39c12';
            if (msgPanel) msgPanel.style.borderLeftColor = '#f39c12';
        } else if (actionType === 'reject') {
            headerIcon.style.display = 'none'; // USER requested removal
            if (msgPanel) msgPanel.style.borderLeftColor = '#e74c3c';
        } else {
            headerIcon.style.display = 'inline-block';
            headerIcon.className = 'fas fa-shield-alt';
            headerIcon.style.color = '#27ae60';
            if (msgPanel) msgPanel.style.borderLeftColor = '#27ae60';
        }
    }

    setTimeout(() => {
        if (actionType === 'reject' && reasonInput) {
            reasonInput.focus();
        } else {
            document.getElementById('generic_auth_password').focus();
        }
    }, 150);
}

function closePasswordConfirmModal() {
    document.getElementById('passwordConfirmModal').style.display = 'none';
    document.body.style.overflow = 'auto';
    targetFormForPassword = null;
}

async function verifyPOPassword(password) {
    try {
        const response = await fetch('verify_password.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                password: password,
                action_type: pendingActionType,
                item_details: pendingItemDetails
            })
        });

        if (!response.ok) {
            return false;
        }

        const data = await response.json();
        return data.success === true;
    } catch (err) {
        console.error('PO password verification failed:', err);
        return false;
    }
}

async function confirmActionWithPassword() {
    const password = document.getElementById('generic_auth_password').value.trim();
    if (!password) {
        showToast('Please enter your password to confirm.', 'error');
        return;
    }

    if (targetFormForPassword) {
        const form = document.getElementById(targetFormForPassword);

        // Handle reason input for reject/void actions
        const reasonElement = document.getElementById('password_confirm_reason');
        if (reasonElement && reasonElement.offsetParent !== null) {
            const reason = reasonElement.value.trim();
            if (!reason) {
                showToast('Please provide a reason for this action.', 'error');
                reasonElement.focus();
                return;
            }
            let hiddenReason = null;
            if (targetFormForPassword === 'rejectForm') {
                hiddenReason = document.getElementById('hidden_reject_reason');
            } else if (targetFormForPassword === 'voidSaleForm') {
                hiddenReason = document.getElementById('void_sale_reason');
            }
            if (hiddenReason) hiddenReason.value = reason;
        }

        // Disable button while verifying
        const confirmBtn = document.getElementById('passwordConfirmBtn');
        const originalHtml = confirmBtn ? confirmBtn.innerHTML : '';
        if (confirmBtn) {
            confirmBtn.disabled = true;
            confirmBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';
        }

        const verified = await verifyPOPassword(password);

        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.innerHTML = originalHtml;
        }

        if (!verified) {
            showToast('Incorrect password. Please try again.', 'error');
            const pwdField = document.getElementById('generic_auth_password');
            if (pwdField) {
                pwdField.value = '';
                pwdField.focus();
            }
            return;
        }

        let pwdInput = form.querySelector('input[name="auth_password"]');
        if (!pwdInput) {
            pwdInput = document.createElement('input');
            pwdInput.type = 'hidden';
            pwdInput.name = 'auth_password';
            form.appendChild(pwdInput);
        }
        pwdInput.value = password;

        closePasswordConfirmModal();
        form.submit();
    }
}

/**
 * Approve Purchase Order
 */
/**
 * Approve Purchase Order — opens password confirmation modal
 */
function approvePO(poId, poNumber) {
    document.getElementById('approve_po_id').value = poId;
    openPasswordConfirmModal(
        'approveForm',
        `<strong>Approve Purchase Order</strong><br><span style="color:var(--text-secondary)">${poNumber}</span><br><br>Approving will allow this order to be received into inventory. Enter your password to continue.`,
        'approve'
    );
}

/**
 * Reject Purchase Order — opens password confirmation modal
 */
function rejectPO(poId, poNumber) {
    document.getElementById('reject_po_id').value = poId;
    openPasswordConfirmModal(
        'rejectForm',
        `<strong>Reject Purchase Order</strong><br><span style="color:var(--text-secondary)">${poNumber}</span><br><br>Rejecting this PO will notify the requester and cancel the transaction. Enter your password and reason below.`,
        'reject'
    );
}

/**
 * Open Receive Modal
 */
let currentProductVariants = [];
let breakdownRowCounter = 0;

let receiveOriginalSize = '';
let receiveOriginalColor = '';
let receiveIsSizeAssorted = false;
let receiveIsColorAssorted = false;
let receiveProductName = '';
let receiveProductID = null;
let receiveProductCostPrice = 0;
let receiveProductIsFreebie = false;

// ===== ASSORTED BREAKDOWN FUNCTIONS =====
let currentReceivePO = null;

function addAssortedBreakdownRow() {
    const tbody = document.getElementById('assorted_breakdown_body');
    if (!tbody) return;
    const tr = document.createElement('tr');
    tr.style.borderBottom = '1px solid var(--border-color, #222)';

    const isColorFixed = !receiveIsColorAssorted && receiveOriginalColor;
    const colorBg = isColorFixed ? 'rgba(255,255,255,0.05)' : 'var(--secondary-bg, #111)';
    const colorReadonly = isColorFixed ? 'readonly' : '';
    const colorVal = isColorFixed ? receiveOriginalColor : '';

    const isSizeFixed = !receiveIsSizeAssorted && receiveOriginalSize;
    const sizeBg = isSizeFixed ? 'rgba(255,255,255,0.05)' : 'var(--secondary-bg, #111)';
    const sizeReadonly = isSizeFixed ? 'readonly' : '';
    const sizeVal = isSizeFixed ? receiveOriginalSize : '';

    const inputStyle = 'padding:5px 7px; border-radius:6px; border:1px solid var(--border-color); background:var(--secondary-bg, #111); color:var(--text-primary); font-size:0.82rem; text-align:center;';

    tr.innerHTML = `
        <td style="padding:6px 8px;">
            <div style="font-weight:600;color:var(--text-primary,#eee);line-height:1.3;margin-bottom:5px;">${typeof receiveProductName !== 'undefined' ? receiveProductName : 'New Product'}</div>
            <div style="font-size:0.82rem;color:var(--text-secondary,#aaa);margin-bottom:3px;">Color</div>
            <input type="text" placeholder="e.g. Black" class="bd-color" value="${colorVal}" ${colorReadonly}
                style="width:100%; padding:5px 7px; border-radius:6px; border:1px solid var(--border-color); background:${colorBg}; color:var(--text-primary); font-size:0.82rem;"
                oninput="handleAssortedVariantFieldInput(this); validateAssortedBreakdown()" onblur="checkAssortedVariantAvailability(this)">
            <div style="font-size:0.82rem;color:var(--text-secondary,#aaa);margin-top:6px;margin-bottom:3px;">Size</div>
            <input type="text" placeholder="e.g. 10US" class="bd-size" value="${sizeVal}" ${sizeReadonly}
                style="width:100%; padding:5px 7px; border-radius:6px; border:1px solid var(--border-color); background:${sizeBg}; color:var(--text-primary); font-size:0.82rem;"
                oninput="handleAssortedVariantFieldInput(this); validateAssortedBreakdown()" onblur="checkAssortedVariantAvailability(this)">
            <div class="bd-variant-status" style="display:none;margin-top:7px;color:#f39c12;font-size:0.76rem;line-height:1.35;"></div>
        </td>
        <td style="padding:6px 8px; text-align:center; vertical-align:middle;">
            <input type="number" class="bd-cost-price" value="${receiveProductCostPrice.toFixed(2)}" readonly tabindex="-1"
                style="width:82px;padding:5px 6px;border-radius:6px;border:1px solid var(--border-color);background:rgba(255,255,255,0.06);color:var(--text-secondary);font-size:0.82rem;text-align:center;">
        </td>
        <td style="padding:6px 8px; text-align:center; vertical-align:middle;">
            <input type="text" placeholder="Scan/Type Barcode *" class="bd-barcode" required
                style="width:112px; padding:5px 7px; border-radius:6px; border:1px solid var(--accent-primary, #c11b17); background:var(--secondary-bg, #111); color:var(--text-primary); font-size:0.82rem;"
                oninput="rememberAssortedBarcode(this)" onchange="autofillAssortedBarcode(this)">
        </td>
        <td style="padding:6px 8px; text-align:center; vertical-align:middle;">
            <input type="number" min="0" step="1" placeholder="0" class="bd-qty-recv"
                style="width:70px; ${inputStyle}"
                onchange="syncAssortedRow(this, 'recv')">
        </td>
        <td style="padding:6px 8px; text-align:center; vertical-align:middle;">
            <button type="button" onclick="removeAssortedBreakdownRow(this)"
                style="background:rgba(231,76,60,0.15); border:1px solid rgba(231,76,60,0.3); color:#e74c3c; border-radius:6px; padding:6px 10px; cursor:pointer; font-size:0.85rem;"
                title="Remove row"
<i class="fas fa-trash"></i>
            </button>
        </td>
    `;
    tbody.appendChild(tr);
}


function rememberAssortedBarcode(input) {
    if (input && !input.readOnly) {
        input.dataset.enteredBarcode = input.value;
    }
}

function handleAssortedVariantFieldInput(changedInput) {
    const row = changedInput.closest('tr');
    if (!row) return;

    const barcodeInput = row.querySelector('.bd-barcode');
    const status = row.querySelector('.bd-variant-status');
    if (barcodeInput && barcodeInput.readOnly) {
        barcodeInput.value = barcodeInput.dataset.enteredBarcode || '';
        barcodeInput.readOnly = false;
        barcodeInput.style.borderColor = 'var(--accent-primary, #c11b17)';
    }
    if (status) status.style.display = 'none';
}

async function checkAssortedVariantAvailability(changedInput) {
    const row = changedInput.closest('tr');
    if (!row || !receiveProductID) return;

    const color = row.querySelector('.bd-color')?.value.trim() || '';
    const size = row.querySelector('.bd-size')?.value.trim() || '';
    const barcodeInput = row.querySelector('.bd-barcode');
    const status = row.querySelector('.bd-variant-status');
    if (!color || !size || !barcodeInput) return;

    try {
        const params = new URLSearchParams({
            barcode: '',
            check_variant: '1',
            product_id: String(receiveProductID),
            color,
            size
        });
        const response = await fetch(`fetch_product_by_barcode.php?${params.toString()}`);
        const data = await response.json();
        const variant = data.variant;

        if (variant && variant.Barcode) {
            const currentBarcode = barcodeInput.value.trim();
            barcodeInput.value = variant.Barcode;
            barcodeInput.readOnly = true;
            barcodeInput.style.borderColor = '#f39c12';
            if (status) {
                status.style.display = 'block';
                status.innerHTML = `<i class="fas fa-info-circle"></i> This color and size already exists with barcode <strong>${variant.Barcode}</strong>.`;
            }
            if (currentBarcode !== variant.Barcode) {
                validateAssortedBreakdown();
            }
        } else if (status) {
            status.style.display = 'none';
        }
    } catch (error) {
        console.error('Variant availability lookup failed:', error);
    }
}
// Normalize assorted quantities without automatically assigning the balance to the other field.
function syncAssortedRow(changedInput, field) {
    // Clamp negative input to 0
    let thisValue = parseInt(changedInput.value, 10);
    if (isNaN(thisValue) || thisValue < 0) {
        changedInput.value = 0;
        thisValue = 0;
    } else {
        changedInput.value = thisValue; // normalize / strip leading zeros
    }

    validateAssortedBreakdown();
}

async function autofillAssortedBarcode(input) {
    const barcode = input.value.trim();
    if (!barcode) return;
    try {
        const response = await fetch(`fetch_product_by_barcode.php?barcode=${encodeURIComponent(barcode)}`);
        const data = await response.json();

        const row = input.closest('tr');
        if (!row) return;

        const colorInput = row.querySelector('.bd-color');
        const sizeInput = row.querySelector('.bd-size');

        // Check if fields were originally fixed by PO (not assorted)
        const isColorFixed = !receiveIsColorAssorted && receiveOriginalColor;
        const isSizeFixed = !receiveIsSizeAssorted && receiveOriginalSize;

        if (data.product) {
            // Prevent using a barcode that belongs to a completely different product
            if (typeof receiveProductID !== 'undefined' && receiveProductID) {
                if (String(data.product.Product_ID) !== String(receiveProductID)) {
                    alert('Barcode Conflict: This barcode is already assigned to a different product (' + (data.product.Product_Name || 'Unknown Product') + ').It cannot be received here because it does not match the product ordered');
                    input.value = ''; // clear the barcode input so they have to scan/type again
                    return;
                }
            }

            // Existing barcode found: auto-fill and make readonly
            if (colorInput && !isColorFixed) {
                colorInput.value = data.product.Color_Name || '';
                colorInput.setAttribute('readonly', 'readonly');
                colorInput.style.background = 'rgba(255,255,255,0.05)';
            }
            if (sizeInput && !isSizeFixed) {
                sizeInput.value = data.product.Size || '';
                sizeInput.setAttribute('readonly', 'readonly');
                sizeInput.style.background = 'rgba(255,255,255,0.05)';
            }

            // Automatically increment QTY Receiving for repeated scans in the same row.
            const recvInput = row.querySelector('.bd-qty-recv');
            const recvVal = parseFloat(recvInput.value) || 0;

            if (recvVal === 0) {
                recvInput.value = 1;
                syncAssortedRow(recvInput, 'recv');
            } else {
                // Auto-increment on subsequent scans in the same row
                recvInput.value = recvVal + 1;
                syncAssortedRow(recvInput, 'recv');
            }
        } else {
            // New barcode: allow editing color and size (unless fixed by PO)
            if (colorInput && !isColorFixed) {
                colorInput.removeAttribute('readonly');
                colorInput.style.background = 'var(--secondary-bg, #111)';
            }
            if (sizeInput && !isSizeFixed) {
                sizeInput.removeAttribute('readonly');
                sizeInput.style.background = 'var(--secondary-bg, #111)';
            }
        }
    } catch (e) {
        console.error("Barcode lookup failed:", e);
    }
}

function removeAssortedBreakdownRow(btn) {
    const tr = btn.closest('tr');
    tr.remove();
    validateAssortedBreakdown();
}

function validateAssortedBreakdown() {
    const section = document.getElementById('assorted_breakdown_section');
    if (!section) return;
    const targetQty = parseFloat(section.dataset.targetQty || 0);
    const tbody = document.getElementById('assorted_breakdown_body');
    const submitBtn = document.getElementById('receive_submit_btn') || document.querySelector('#poReceiveForm button[type="submit"]');
    const statusDiv = document.getElementById('assorted_qty_status');

    if (!statusDiv) return;

    // The unreceived balance is automatically returned to the seller.
    let totalReceiving = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
        const recv = parseFloat(tr.querySelector('.bd-qty-recv')?.value || 0);
        totalReceiving += recv;
    });
    const returned = Math.max(0, targetQty - totalReceiving);
    const returnedInput = document.getElementById('assorted_qty_returned');
    if (returnedInput) returnedInput.value = returned;

    // Auto-minus badge update
    const badge = document.getElementById('assorted_remaining_split_badge');
    if (badge) {
        if (returned === 0) {
            badge.innerHTML = `<i class="fas fa-check-circle" style="color:#2ecc71;margin-right:4px;"></i>Split Complete`;
            badge.style.color = '#2ecc71';
        } else if (returned > 0) {
            badge.innerHTML = `Returned to Seller: ${returned} units`;
            badge.style.color = '#fff';
        } else {
            badge.innerHTML = `Returned to Seller: 0 units`;
            badge.style.color = '#e74c3c';
        }
    }

    const over = totalReceiving > targetQty + 0.001;
    const hasAny = totalReceiving > 0;
    statusDiv.style.display = 'block';

    if (!over && hasAny) {
        const exactly = Math.abs(totalReceiving - targetQty) < 0.001;
        statusDiv.style.background = exactly ? 'rgba(46,204,113,0.12)' : 'rgba(52,152,219,0.1)';
        statusDiv.style.color = exactly ? '#2ecc71' : '#3498db';
        statusDiv.style.border = exactly ? '1px solid rgba(46,204,113,0.3)' : '1px solid rgba(52,152,219,0.3)';
        statusDiv.innerHTML = exactly
            ? `<i class="fas fa-check-circle" style="margin-right:6px;"></i>Full receipt: <strong>${totalReceiving}</strong> / ${targetQty} units`
            : `<i class="fas fa-info-circle" style="margin-right:6px;"></i>Receiving: <strong>${totalReceiving}</strong> of ${targetQty} units — <strong>${returned}</strong> will be returned.`;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.style.opacity = '1';
            submitBtn.title = '';
        }
    } else {
        statusDiv.style.background = over ? 'rgba(231,76,60,0.1)' : 'rgba(243,156,18,0.1)';
        statusDiv.style.color = over ? '#e74c3c' : '#f39c12';
        statusDiv.style.border = over ? '1px solid rgba(231,76,60,0.3)' : '1px solid rgba(243,156,18,0.3)';
        statusDiv.innerHTML = over
            ? `<i class="fas fa-exclamation-circle" style="margin-right:6px;"></i>Exceeds ordered quantity by ${(total - targetQty).toFixed(0)} units!`
            : `<i class="fas fa-hourglass-half" style="margin-right:6px;"></i>Enter at least 1 unit to receive or return.`;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.style.opacity = '0.5';
            submitBtn.title = over ? 'Total exceeds ordered quantity' : 'Enter at least 1 unit';
        }
    }
    // Show/hide Reason for Return based on the aggregate returned quantity.
    const totalReturned = returned;
    const reasonGroup = document.getElementById('return_reason_group');
    if (reasonGroup) {
        reasonGroup.style.display = totalReturned > 0 ? 'block' : 'none';
        const reasonInput = document.getElementById('return_reason');
        if (reasonInput && totalReturned === 0) reasonInput.value = '';
    }
    updateReceiveModalStats();
}

function updateReceivePriceValidation() {
    const sellingInput = document.getElementById('selling_price');
    const submitBtn = document.getElementById('receive_submit_btn');
    if (!sellingInput || !submitBtn || !sellingInput.name) return;

    const sellingPrice = parseFloat(sellingInput.value || 0);
    const costPrice = parseFloat(sellingInput.dataset.costPrice || 0);
    const isFreebie = sellingInput.dataset.isFreebie === '1';
    const isValid = isFreebie
        ? Number.isFinite(sellingPrice) && sellingPrice === 0
        : Number.isFinite(sellingPrice) && sellingPrice > 0 && sellingPrice >= costPrice;

    submitBtn.disabled = !isValid;
    submitBtn.style.opacity = isValid ? '1' : '0.5';
    submitBtn.style.cursor = isValid ? 'pointer' : 'not-allowed';
    submitBtn.title = isValid ? 'Confirm receipt' : (isFreebie ? 'Sock-Freebies selling price is fixed at ₱0.00.' : `Selling price must not be lower than the PO cost price of ₱${costPrice.toFixed(2)}.`);

    if (sellingInput.value && !isValid) {
        sellingInput.setCustomValidity(`Selling price must not be lower than ₱${costPrice.toFixed(2)}.`);
    } else {
        sellingInput.setCustomValidity('');
    }
}

function validateReceiveRow(input) {
    const row = input.closest('tr');
    if (!row) return;
    const qtyInput = row.querySelector('input[name="quantity_received[]"]');
    const qty = parseFloat(qtyInput?.value || 0);
    const sellingInput = row.querySelector('.receive-selling-price');
    if (!qtyInput || !sellingInput) return;
    const costPrice = parseFloat(sellingInput.dataset.costPrice || 0);
    const isFreebie = sellingInput.dataset.isFreebie === '1';
    const maxQty = parseFloat(qtyInput.max || 0);
    const validQty = Number.isFinite(qty) && qty >= 0 && qty <= maxQty;
    qtyInput.setCustomValidity(validQty ? '' : `Received quantity must be from 0 to ${maxQty}.`);
    sellingInput.required = qty > 0 && !isFreebie;

    const price = parseFloat(sellingInput.value || 0);
    const validPrice = isFreebie || qty <= 0 || (Number.isFinite(price) && price > 0 && price >= costPrice);
    sellingInput.setCustomValidity(validPrice ? '' : `Selling price must not be lower than the PO cost price of ₱${costPrice.toFixed(2)}.`);
}

function prepareReceiveSubmit() {
    const sellingInput = document.getElementById('selling_price');
    if (sellingInput && sellingInput.name) {
        const sellingPrice = parseFloat(sellingInput.value || 0);
        const costPrice = parseFloat(sellingInput.dataset.costPrice || 0);
        const isFreebie = sellingInput.dataset.isFreebie === '1';

        if (isFreebie && sellingPrice !== 0) {
            showPOModalError('Sock-Freebies selling price must remain ₱0.00.');
            return false;
        }

        if (!isFreebie && (!Number.isFinite(sellingPrice) || sellingPrice <= 0)) {
            showPOModalError('Selling price is required and must be greater than zero.');
            return false;
        }

        if (!isFreebie && sellingPrice < costPrice) {
            showPOModalError(`Selling price must not be lower than the PO cost price of ₱${costPrice.toFixed(2)}.`);
            return false;
        }
    }

    const batchRows = document.querySelectorAll('#batch_receive_table tbody tr');
    for (const row of batchRows) {
        const qtyInput = row.querySelector('input[name="quantity_received[]"]');
        const returnInput = row.querySelector('input[name="quantity_returned[]"]');
        const priceInput = row.querySelector('.receive-selling-price');
        if (!qtyInput || !returnInput || !priceInput) continue;
        const remaining = parseFloat(qtyInput.max || 0);
        const qty = parseFloat(qtyInput.value || 0);
        const returned = parseFloat(returnInput.value || 0);
        if (!Number.isFinite(qty) || qty < 0 || qty > remaining) {
            showPOModalError(`Received quantity must be between 0 and ${remaining} for each PO row.`);
            return false;
        }
        if (!Number.isFinite(returned) || returned < 0 || returned > remaining || qty + returned > remaining + 0.001) {
            showPOModalError(`Received and returned quantities cannot exceed the remaining quantity (${remaining}) for each PO row.`);
            return false;
        }
        const isFreebie = priceInput.dataset.isFreebie === '1';
        const costPrice = parseFloat(priceInput.dataset.costPrice || 0);
        const sellingPrice = parseFloat(priceInput.value || 0);
        if (qty > 0 && !isFreebie && (!Number.isFinite(sellingPrice) || sellingPrice <= 0 || sellingPrice < costPrice)) {
            showPOModalError(`Enter a valid selling price that is not lower than the PO cost price of ₱${costPrice.toFixed(2)}.`);
            priceInput.focus();
            return false;
        }
    }

    const section = document.getElementById('assorted_breakdown_section');
    if (!section) return true; // not assorted flow, proceed normally

    // Gather breakdown rows
    const tbody = document.getElementById('assorted_breakdown_body');
    if (!tbody) return true;

    const rows = tbody.querySelectorAll('tr');
    const poId = section.dataset.poId;
    const targetQty = parseFloat(section.dataset.targetQty || 0);
    const breakdown = [];
    const breakdownBarcodes = new Set();
    let duplicateBarcode = '';

    let totalQty = 0;
    let valid = true;
    rows.forEach(tr => {
        const color = tr.querySelector('.bd-color')?.value.trim() || '';
        const size = tr.querySelector('.bd-size')?.value.trim() || '';
        const bc = tr.querySelector('.bd-barcode')?.value.trim() || '';
        // Assorted rows contain receiving quantities only; returns are aggregated below.
        const qtyRecvEl = tr.querySelector('.bd-qty-recv');
        const qtyRecv = qtyRecvEl ? (parseFloat(qtyRecvEl.value) || 0) : 0;
        const qty = qtyRecv;

        if (!color || !size || qty <= 0 || !bc) { valid = false; return; }
        if (breakdownBarcodes.has(bc)) {
            duplicateBarcode = bc;
            valid = false;
            return;
        }
        breakdownBarcodes.add(bc);
        breakdown.push({ color, size, qty, qty_received: qtyRecv, qty_returned: 0, barcode: bc });
        totalQty += qty;
    });

    if (duplicateBarcode) {
        showPOAuthError(`Duplicate barcode detected: '${duplicateBarcode}'. Each color variant must have a unique barcode.`);
        return false;
    }

    if (!valid) {
        showPOModalError(`Each row must have Color, Size, Barcode, and at least 1 unit (Receiving or Returned).`);
        return false;
    }
    if (totalQty > targetQty + 0.001) {
        showPOModalError(`Total cannot exceed the remaining ordered quantity (${targetQty} units).`);
        return false;
    }
    if (totalQty <= 0) {
        showPOModalError(`Please enter at least one unit to receive or return.`);
        return false;
    }

    // Inject the breakdown as a hidden input
    const existing = document.getElementById('hidden_assorted_bd_input');
    if (existing) existing.remove();
    const input = document.createElement('input');
    input.type = 'hidden';
    input.id = 'hidden_assorted_bd_input';
    input.name = 'assorted_breakdown_' + poId;
    input.value = JSON.stringify(breakdown);
    document.getElementById('poReceiveForm').appendChild(input);

    const existingReturned = document.getElementById('hidden_assorted_returned_qty');
    if (existingReturned) existingReturned.remove();
    const returnedQtyInput = document.createElement('input');
    returnedQtyInput.type = 'hidden';
    returnedQtyInput.id = 'hidden_assorted_returned_qty';
    returnedQtyInput.name = 'assorted_returned_qty';
    returnedQtyInput.value = Math.max(0, targetQty - totalQty);
    document.getElementById('poReceiveForm').appendChild(returnedQtyInput);

    // Inject quantity_received = sum of qty_received across all rows
    const totalReceived = breakdown.reduce((s, r) => s + r.qty_received, 0);
    const existingQty = document.getElementById('hidden_receive_qty_input');
    if (existingQty) existingQty.remove();
    const qtyInput = document.createElement('input');
    qtyInput.type = 'hidden';
    qtyInput.id = 'hidden_receive_qty_input';
    qtyInput.name = 'quantity_received';
    qtyInput.value = totalReceived;
    document.getElementById('poReceiveForm').appendChild(qtyInput);

    return true;
}

function openReceiveModal(poNumber) {
    const modal = document.getElementById('receiveModal');
    if (!modal) return;

    // Find the PO from the global purchaseOrders array
    const po = purchaseOrders.find(p => p.PO_Number === poNumber);
    if (!po) { alert('Could not find PO data for: ' + poNumber); return; }
    currentReceivePO = po;

    // -- Header fields --
    const poIdInput = document.getElementById('receive_po_id');
    if (poIdInput) poIdInput.value = po.Purchase_Order_ID; // kept for backward compatibility

    const poNumberDisplay = document.getElementById('receive_po_number');
    if (poNumberDisplay) poNumberDisplay.textContent = poNumber;

    // Aggregate totals for stats bar
    const totalOrdered = po.Quantity_Ordered;
    const totalReceived = po.Quantity_Received;
    const totalRemaining = totalOrdered - totalReceived;

    const qtyOrdered = document.getElementById('receive_qty_ordered');
    if (qtyOrdered) qtyOrdered.textContent = totalOrdered;
    const qtyReceived = document.getElementById('receive_qty_received');
    if (qtyReceived) qtyReceived.textContent = totalReceived;
    const qtyRemaining = document.getElementById('receive_qty_remaining');
    if (qtyRemaining) qtyRemaining.textContent = totalRemaining;

    const sellingInput = document.getElementById('selling_price');
    const costInput = document.getElementById('receive_cost_price');
    const singlePriceGroup = document.getElementById('receive_single_price_group');
    const costPrice = parseFloat(po.Cost_Price || po.Items?.[0]?.Cost_Price || 0);
    const existingSellingPrice = parseFloat(po.Selling_Price || po.Items?.[0]?.Selling_Price || 0);
    if (singlePriceGroup) singlePriceGroup.style.display = 'none';
    if (sellingInput) {
        sellingInput.removeAttribute('name');
        sellingInput.readOnly = false;
        sellingInput.dataset.isFreebie = '0';
        sellingInput.dataset.costPrice = String(costPrice);
        const preferredValue = Number.isFinite(existingSellingPrice) && existingSellingPrice > 0 ? existingSellingPrice : (Number.isFinite(costPrice) && costPrice > 0 ? costPrice + 1 : 0.01);
        sellingInput.value = preferredValue.toFixed(2);
        sellingInput.addEventListener('input', updateReceivePriceValidation, { once: false });
    }
    if (costInput) {
        costInput.value = Number.isFinite(costPrice) && costPrice > 0 ? `₱${costPrice.toFixed(2)}` : '₱0.00';
    }
    updateReceivePriceValidation();

    // -- Reset simple fields --
    const riderInput = document.getElementById('rider_name');
    if (riderInput) riderInput.value = '';
    const reasonGroup = document.getElementById('return_reason_group');
    if (reasonGroup) reasonGroup.style.display = 'none';
    const reasonInput = document.getElementById('return_reason');
    if (reasonInput) reasonInput.value = '';

    // -- Hide old single-item quantity inputs, we replace with per-item table --
    const oldQtyRow = document.querySelector('.form-row');
    if (oldQtyRow) oldQtyRow.style.display = 'none';

    // Hide breakdown section (not needed for batch)
    const breakdownSection = document.getElementById('receive_breakdown_section');
    if (breakdownSection) breakdownSection.style.display = 'none';

    // -- Build per-item table --
    // Remove existing batch table or assorted section if any (handles re-opening modal)
    const existingTable = document.getElementById('batch_receive_table');
    if (existingTable) existingTable.remove();
    const existingAssorted = document.getElementById('assorted_breakdown_section');
    if (existingAssorted) existingAssorted.remove();
    // Also clean up previously-injected hidden inputs
    const prevBd = document.getElementById('hidden_assorted_bd_input');
    if (prevBd) prevBd.remove();
    const prevQty = document.getElementById('hidden_receive_qty_input');
    if (prevQty) prevQty.remove();

    // Determine which items are still receivable (APPROVED)
    const rawItems = po.Items || [];
    let items = [];

    // Expand items with comma-separated colors into distinct variant rows
    rawItems.forEach(item => {
        const colorStr = (item.Color_Name || '').trim();
        if (colorStr.indexOf(',') !== -1) {
            const colors = colorStr.split(',').map(c => c.trim()).filter(Boolean);
            if (colors.length > 1) {
                const totalOrd = parseFloat(item.Quantity_Ordered) || 0;
                const totalRec = parseFloat(item.Quantity_Received) || 0;
                const baseOrd = Math.floor(totalOrd / colors.length);
                const remOrd = totalOrd % colors.length;
                const baseRec = Math.floor(totalRec / colors.length);
                const remRec = totalRec % colors.length;

                colors.forEach((color, idx) => {
                    const ord = baseOrd + (idx < remOrd ? 1 : 0);
                    const rec = baseRec + (idx < remRec ? 1 : 0);
                    items.push({
                        ...item,
                        Color_Name: color,
                        Quantity_Ordered: ord,
                        Quantity_Received: rec,
                        isMultiColorVariant: true,
                        parentPoId: item.Purchase_Order_ID,
                        isFirstColorOfItem: idx === 0
                    });
                });
                return;
            }
        }
        items.push(item);
    });

    // Check if any item in the PO has Assorted color or size
    const assortedItem = items.find(item =>
        (item.Color_Name || '').toLowerCase() === 'assorted' ||
        (item.Size || '').toLowerCase() === 'assorted'
    );
    const hasAssorted = assortedItem !== undefined;

    let tableHtml = '';

    if (hasAssorted) {
        if (singlePriceGroup) singlePriceGroup.style.display = 'block';
        if (sellingInput) sellingInput.name = 'item_selling_price[]';
        // Record globals for row population
        receiveOriginalSize = assortedItem.Size || '';
        receiveOriginalColor = assortedItem.Color_Name || '';
        receiveIsSizeAssorted = receiveOriginalSize.toLowerCase() === 'assorted';
        receiveIsColorAssorted = receiveOriginalColor.toLowerCase() === 'assorted';
        receiveProductName = ((assortedItem.Brand ? assortedItem.Brand + ' ' : '') + (assortedItem.Product_Name || 'New Product')).trim();
        receiveProductID = assortedItem.Product_ID || null;
        receiveProductCostPrice = parseFloat(assortedItem.Cost_Price || 0);
        const assortedCategory = String(assortedItem.Category_Name || '').toLowerCase();
        const assortedProductName = `${assortedItem.Brand || ''} ${assortedItem.Product_Name || ''}`.toLowerCase();
        receiveProductIsFreebie = assortedCategory.includes('sock-freebie') || assortedProductName.includes('sock-freebie');
        if (sellingInput) {
            sellingInput.dataset.isFreebie = receiveProductIsFreebie ? '1' : '0';
            if (receiveProductIsFreebie) {
                sellingInput.value = '0.00';
                sellingInput.readOnly = true;
            }
        }
        updateReceivePriceValidation();

        // ASSORTED BREAKDOWN TABLE
        const firstPoId = assortedItem.Purchase_Order_ID || po.Purchase_Order_ID;
        tableHtml = `
        <div id="assorted_breakdown_section" data-target-qty="${totalRemaining}" data-po-id="${firstPoId}" style="margin:16px 0;border:1px solid var(--accent-primary, #c11b17);border-radius:10px;overflow:hidden;">
            <div style="background:var(--accent-primary, #c11b17);color:white;padding:12px 15px;font-weight:600;font-size:0.95rem;display:flex;justify-content:space-between;align-items:center;">
                <div>
                    <i class="fas fa-boxes" style="margin-right:8px;"></i>Assorted Item Received
                </div>
                <div id="assorted_remaining_split_badge" style="font-size:0.85rem;background:rgba(0,0,0,0.2);padding:4px 10px;border-radius:12px;transition:color 0.2s;">
                    Required to Split: ${totalRemaining} units
                </div>
            </div>
            <div style="padding:15px;background:var(--bg-primary, #0a0a0a);">
                <p style="color:var(--text-secondary, #aaa);font-size:0.85rem;margin-bottom:15px;line-height:1.4;">
                    This PO contains "Assorted" items. You cannot receive assorted items directly into inventory. 
                    Please break down the ${totalRemaining} units exactly by providing the specific variant color, size, barcode, and quantities you received.
                </p>
                <div id="assorted_qty_status" style="display:none;margin-bottom:15px;padding:10px;border-radius:6px;font-size:0.9rem;text-align:center;"></div>
                <div style="overflow-x:auto;max-width:100%;">
                <table style="width:100%;min-width:520px;border-collapse:collapse;font-size:0.8rem;margin-bottom:8px;">
                    <thead>
                        <tr style="background:var(--secondary-bg, #1a1a1a);">
                            <th style="padding:8px 10px;text-align:left;color:var(--text-secondary, #aaa);font-weight:700;font-size:0.75rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">PRODUCT</th>
                            <th style="padding:8px 10px;text-align:center;color:var(--text-secondary, #aaa);font-weight:700;font-size:0.75rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">UNIT COST</th>
                            <th style="padding:8px 10px;text-align:center;color:var(--text-secondary, #aaa);font-weight:700;font-size:0.75rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">BARCODE</th>
                            <th style="padding:8px 10px;text-align:center;color:var(--text-secondary, #aaa);font-weight:700;font-size:0.75rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">QTY RECEIVING</th>
                            <th style="padding:8px 10px;text-align:center;color:var(--text-secondary, #aaa);font-weight:700;font-size:0.75rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">ACTION</th>
                        </tr>
                    </thead>
                    <tbody id="assorted_breakdown_body">
                        <!-- Rows injected via JS -->
                    </tbody>
                </table>
                </div>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:10px;">
                    <label style="display:flex;align-items:center;gap:8px;color:var(--text-secondary,#aaa);font-size:0.82rem;font-weight:700;">
                        QTY RETURNED
                        <input type="number" id="assorted_qty_returned" value="${totalRemaining}" readonly
                            style="width:76px;padding:6px 8px;text-align:center;border:1px solid rgba(243,156,18,.5);border-radius:6px;background:rgba(243,156,18,.1);color:#f39c12;font-weight:700;">
                    </label>
                    <button type="button" onclick="addAssortedBreakdownRow()" style="background:var(--secondary-bg, #222);border:1px dashed var(--border-color, #555);color:var(--text-primary, #ddd);padding:6px 14px;border-radius:6px;cursor:pointer;font-size:0.82rem;display:flex;align-items:center;gap:6px;height:32px;">
                        <i class="fas fa-plus"></i> Add Variant Row
                    </button>
                </div>
            </div>
        </div>`;
    } else {
        // STANDARD BATCH RECEIVE TABLE
        tableHtml = `
        <div id="batch_receive_table" style="margin:10px 0;border:1px solid var(--border-color);border-radius:10px;overflow-x:auto;overflow-y:hidden;max-width:100%;scrollbar-width:thin;">
            <table style="width:100%;min-width:900px;border-collapse:collapse;font-size:0.8rem;">
                <thead>
                    <tr style="background:var(--secondary-bg,#1a1a1a);">
                        <th style="padding:6px 8px;text-align:left;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">PRODUCT</th>
                        <th style="padding:6px 8px;text-align:center;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">BARCODE</th>
                        <th style="padding:6px 8px;text-align:center;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">ORDERED</th>
                        <th style="padding:6px 8px;text-align:center;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">RECEIVED</th>
                        <th style="padding:6px 8px;text-align:center;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">COST PRICE</th>
                        <th style="padding:6px 8px;text-align:center;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">SELLING PRICE</th>
                        <th style="padding:6px 8px;text-align:center;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">QTY RECEIVING</th>
                        <th style="padding:6px 8px;text-align:center;color:var(--text-secondary);font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;border-bottom:1px solid var(--border-color);">QTY RETURNED</th>
                    </tr>
                </thead>
                <tbody>
                    ${items.map((item, i) => {
            const remaining = item.Quantity_Ordered - item.Quantity_Received;
            const isDone = remaining <= 0;
            const rowStyle = isDone ? 'opacity:0.45;' : '';
            const costPrice = parseFloat(item.Cost_Price || 0);
            const currentSellingPrice = parseFloat(item.Selling_Price || 0);
            const itemName = `${item.Brand || ''} ${item.Product_Name || ''}`.toLowerCase();
            const categoryName = String(item.Category_Name || '').toLowerCase();
            const isFreebie = itemName.includes('sock-freebies') || itemName.includes('sock freebies') || categoryName.includes('sock-freebies') || categoryName.includes('sock freebies');
            const defaultSellingPrice = isFreebie ? 0 : (currentSellingPrice > 0 ? currentSellingPrice : costPrice + 1);
            const multiAttrs = item.isMultiColorVariant ? `data-parent-po-id="${item.parentPoId}" data-variant-color="${item.Color_Name || ''}" data-variant-size="${item.Size || 'One Size'}" data-ordered-qty="${item.Quantity_Ordered}"` : '';
            const poIdInput = `<input type="hidden" name="po_id[]" value="${item.Purchase_Order_ID}">`;
            const colorInput = `<input type="hidden" name="receive_color[]" value="${item.isMultiColorVariant ? (item.Color_Name || '') : ''}">`;
            const sizeInput = `<input type="hidden" name="receive_size[]" value="${item.isMultiColorVariant ? (item.Size || '') : ''}">`;

            return `
                        <tr style="border-bottom:1px solid var(--border-color,#222);${rowStyle}" ${multiAttrs}>
                            <td style="padding:6px 8px;">
                                ${poIdInput}
                                ${colorInput}
                                ${sizeInput}
                                <div style="font-weight:600;color:var(--text-primary,#eee);line-height:1.3;">${item.Brand ? item.Brand + ' ' : ''}${item.Product_Name || 'New Product'}</div>
                                <div style="font-size:0.78rem;color:var(--text-secondary,#777);margin-top:2px;">${item.Size || ''} ${item.Size_Unit || ''} · ${item.Color_Name || ''}</div>
                            </td>
                            <td style="padding:6px 8px;text-align:center;">
                                ${isDone || (item.Barcode && !item.isMultiColorVariant)
                    ? `<span style="font-size:0.85rem;color:var(--text-secondary,#777);">${item.Barcode || 'N/A'}</span><input type="hidden" name="barcode[]" value="${item.Barcode || ''}">`
                    : `<input type="text" name="barcode[]" value="${item.Barcode || ''}" placeholder="Scan/Type Barcode" style="width:130px;text-align:center;background:var(--secondary-bg,#111);border:1px solid var(--border-color,#333);border-radius:6px;padding:5px 6px;color:var(--text-primary,#eee);" onkeydown="if(event.key==='Enter'){event.preventDefault();}">`
                }
                            </td>
                            <td style="padding:6px 8px;text-align:center;color:var(--text-secondary,#888);">${item.Quantity_Ordered}</td>
                            <td style="padding:6px 8px;text-align:center;color:${item.Quantity_Received > 0 ? '#2ecc71' : 'var(--text-secondary,#888)'};">${item.Quantity_Received}</td>
                            <td style="padding:6px 8px;text-align:center;">
                                <input type="number" value="${costPrice.toFixed(2)}" readonly tabindex="-1" style="width:82px;text-align:center;background:rgba(255,255,255,0.06);border:1px solid var(--border-color,#333);border-radius:6px;padding:4px 6px;color:var(--text-secondary,#aaa);font-size:0.8rem;">
                            </td>
                            <td style="padding:6px 8px;text-align:center;">
                                ${isDone
                    ? `<span style="color:var(--text-secondary,#888);">₱${defaultSellingPrice.toFixed(2)}</span><input type="hidden" name="item_selling_price[]" value="${defaultSellingPrice}">`
                    : `<input type="number" name="item_selling_price[]" class="receive-selling-price" value="${defaultSellingPrice.toFixed(2)}" min="${isFreebie ? 0 : costPrice}" step="0.01" data-cost-price="${costPrice}" data-is-freebie="${isFreebie ? '1' : '0'}" ${isFreebie ? 'readonly' : ''} style="width:88px;text-align:center;background:${isFreebie ? 'rgba(255,255,255,0.06)' : 'var(--secondary-bg,#111)'};border:1px solid var(--border-color,#333);border-radius:6px;padding:4px 6px;color:var(--text-primary,#eee);font-size:0.8rem;" oninput="validateReceiveRow(this)">`
                }
                            </td>
                            <td style="padding:6px 8px;text-align:center;">
                                ${isDone
                    ? `<span style="color:#2ecc71;font-size:0.8rem;">&#10003; Complete</span><input type="hidden" name="quantity_received[]" value="0">`
                    : `<input type="number" name="quantity_received[]" value="0" min="0" max="${remaining}" style="width:70px;text-align:center;background:var(--secondary-bg,#111);border:1px solid var(--border-color,#333);border-radius:6px;padding:5px 6px;color:var(--text-primary,#eee);" oninput="syncReceiveReturnRow(this, ${remaining})">`
                }
                            </td>
                            <td style="padding:6px 8px;text-align:center;">
                                ${isDone
                    ? `<input type="hidden" name="quantity_returned[]" value="0">`
                    : `<input type="number" name="quantity_returned[]" value="${remaining}" min="0" max="${remaining}" style="width:70px;text-align:center;background:var(--secondary-bg,#111);border:1px solid var(--border-color,#333);border-radius:6px;padding:5px 6px;color:var(--text-primary,#eee);" oninput="syncReceiveReturnRow(this, ${remaining})">`
                }
                            </td>
                        </tr>`;
        }).join('')}
                </tbody>
            </table>
        </div>`;
    }

    // Insert after the stats bar
    const statsContainer = document.querySelector('.po-modal-stats-container');
    if (statsContainer) {
        statsContainer.insertAdjacentHTML('afterend', tableHtml);
    }

    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';

    // Initialize return reason visibility and stats based on any pre-filled values
    updateReturnReasonVisibility();
    updateReceiveModalStats();
    syncMultiColorBreakdowns();
}

/**
 * Close Receive Modal
 */
function closeReceiveModal() {
    document.getElementById('receiveModal').style.display = 'none';
    document.body.style.overflow = 'auto';
    // Clean up dynamic batch table
    const batchTable = document.getElementById('batch_receive_table');
    if (batchTable) batchTable.remove();
    // Clean up dynamically-injected assorted section (prevent duplication on re-open)
    const dynamicAssorted = document.getElementById('assorted_breakdown_section');
    if (dynamicAssorted) dynamicAssorted.remove();
    // Restore old form-row visibility
    const oldQtyRow = document.querySelector('.form-row');
    if (oldQtyRow) oldQtyRow.style.display = '';
    // Clean up injected hidden inputs
    const hiddenBd = document.getElementById('hidden_assorted_bd_input');
    if (hiddenBd) hiddenBd.remove();
    const hiddenQty = document.getElementById('hidden_receive_qty_input');
    if (hiddenQty) hiddenQty.remove();
    const hiddenReturnedQty = document.getElementById('hidden_assorted_returned_qty');
    if (hiddenReturnedQty) hiddenReturnedQty.remove();
}

/**
 * Open Purchase Order Details Modal
 */
function openPODetails(row) {
    if (!row || !row.dataset) {
        return;
    }

    const modal = document.getElementById('poDetailsModal');
    if (!modal) {
        return;
    }

    const getData = (key, fallback = '-') => row.dataset[key] || fallback;
    const setText = (id, value) => {
        const element = document.getElementById(id);
        if (element) {
            element.textContent = value;
        }
    };

    const qtyOrdered = parseInt(getData('qtyOrdered', '0'), 10);
    const qtyReceived = parseInt(getData('qtyReceived', '0'), 10);
    const qtyRemaining = Math.max(qtyOrdered - qtyReceived, 0);

    setText('detail_po_number', getData('poNumber'));
    setText('detail_status', getData('status'));
    setText('detail_product', getData('productName'));
    setText('detail_variant', `${getData('sku')} / ${getData('size')} / ${getData('colorName')}`);
    setText('detail_supplier', getData('supplierName'));
    setText('detail_supplier_contact', getData('supplierContact'));
    setText('detail_qty_ordered', qtyOrdered.toString());
    setText('detail_qty_received', qtyReceived.toString());
    setText('detail_qty_remaining', qtyRemaining.toString());
    setText('detail_order_date', getData('orderDate'));
    setText('detail_unit_price', getData('unitPrice'));
    setText('detail_total_cost', getData('totalCost'));
    setText('detail_requested_by', getData('requestedBy'));
    setText('detail_approved_by', getData('approvedByName'));
    setText('detail_received_by', getData('receivedByName'));
    setText('detail_reason', getData('reason'));
    setText('detail_po_notes', getData('poNotes'));
    setText('detail_transaction_notes', getData('transactionNotes'));

    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}

/**
 * Close Purchase Order Details Modal
 */
function closePODetailsModal() {
    const modal = document.getElementById('poDetailsModal');
    if (modal) {
        modal.style.display = 'none';
    }
    document.body.style.overflow = 'auto';
}

/**
 * Cancel Purchase Order — opens password confirmation modal
 */
function cancelPO(poId, poNumber) {
    document.getElementById('cancel_po_id').value = poId;
    openPasswordConfirmModal(
        'cancelForm',
        `<strong>Cancel Purchase Order</strong><br><span style="color:var(--text-secondary)">${poNumber}</span><br><br>This action cannot be undone. The order will be permanently cancelled. Enter your password to continue.`,
        'warning'
    );
}

// ============================================
// EVENT LISTENERS FOR PURCHASE ORDERS
// ============================================

/**
 * Sync a per-row Qty Receiving / Qty Returned so their sum equals remaining.
 * Called from the oninput attribute of per-row inputs.
 */
function syncReceiveReturnRow(el, remaining) {
    const row = el.closest('tr');
    if (!row) return;
    const recv = row.querySelector('input[name="quantity_received[]"]');
    const ret = row.querySelector('input[name="quantity_returned[]"]');
    if (!recv || !ret) return;

    let recvVal = parseFloat(recv.value) || 0;
    let retVal = parseFloat(ret.value) || 0;
    if (recvVal < 0 || recvVal > remaining) {
        recv.setCustomValidity(`Received quantity must be between 0 and ${remaining}.`);
        return;
    }
    recv.setCustomValidity('');
    if (retVal < 0 || retVal > remaining) {
        ret.setCustomValidity(`Returned quantity must be between 0 and ${remaining}.`);
        return;
    }
    ret.setCustomValidity('');

    if (el.name && el.name.indexOf('quantity_received') !== -1) {
        // User edited received; returned = remaining - received
        retVal = Math.max(0, remaining - recvVal);
        recv.value = recvVal;
        ret.value = retVal;
    } else {
        // User edited returned; received = remaining - returned
        recvVal = Math.max(0, remaining - retVal);
        recv.value = recvVal;
        ret.value = retVal;
    }
    validateReceiveRow(recv);

    const barcodeInput = row.querySelector('input[name="barcode[]"]');
    if (barcodeInput) {
        if (recvVal > 0) {
            barcodeInput.required = true;
            barcodeInput.placeholder = "Scan/Type Barcode *";
            barcodeInput.style.border = "1px solid var(--accent-primary, #c11b17)";
        } else {
            barcodeInput.required = false;
            barcodeInput.placeholder = "Scan/Type Barcode";
            barcodeInput.style.border = "1px solid var(--border-color, #333)";
        }
    }

    updateReturnReasonVisibility();
    updateReceiveModalStats();
    syncMultiColorBreakdowns();
}

/**
 * Sync multi-color breakdown row inputs into hidden assorted_breakdown_[po_id] inputs
 */
function syncMultiColorBreakdowns() {
    const receiveForm = document.getElementById('poReceiveForm');
    if (!receiveForm) return;

    const multiRows = document.querySelectorAll('#batch_receive_table tbody tr[data-parent-po-id]');
    if (multiRows.length === 0) return;

    const breakdownByPo = {};
    multiRows.forEach(tr => {
        const poId = tr.getAttribute('data-parent-po-id');
        const color = tr.getAttribute('data-variant-color') || '';
        const size = tr.getAttribute('data-variant-size') || 'One Size';
        const ord = parseFloat(tr.getAttribute('data-ordered-qty')) || 0;
        const recvInput = tr.querySelector('input[name="quantity_received[]"]');
        const retInput = tr.querySelector('input[name="quantity_returned[]"]');
        const bcInput = tr.querySelector('input[name="barcode[]"]');

        const qtyRecv = recvInput ? (parseFloat(recvInput.value) || 0) : 0;
        const qtyRet = retInput ? (parseFloat(retInput.value) || 0) : 0;
        const bcVal = bcInput ? bcInput.value.trim() : '';

        if (!breakdownByPo[poId]) {
            breakdownByPo[poId] = [];
        }
        breakdownByPo[poId].push({
            color: color,
            size: size,
            qty: ord,
            qty_received: qtyRecv,
            qty_returned: qtyRet,
            barcode: bcVal
        });
    });

    Object.keys(breakdownByPo).forEach(poId => {
        const inputName = `assorted_breakdown_${poId}`;
        let hiddenInput = receiveForm.querySelector(`input[name="${inputName}"]`);
        if (!hiddenInput) {
            hiddenInput = document.createElement('input');
            hiddenInput.type = 'hidden';
            hiddenInput.name = inputName;
            receiveForm.appendChild(hiddenInput);
        }
        hiddenInput.value = JSON.stringify(breakdownByPo[poId]);
    });
}

function updateReceiveModalStats() {
    if (!currentReceivePO) return;

    const totalOrdered = parseInt(currentReceivePO.Quantity_Ordered || 0, 10);
    const initialReceived = parseInt(currentReceivePO.Quantity_Received || 0, 10);

    let newlyReceiving = 0;

    const batchRecvInputs = document.querySelectorAll('#batch_receive_table input[name="quantity_received[]"]');
    if (batchRecvInputs.length > 0) {
        batchRecvInputs.forEach(input => {
            newlyReceiving += parseFloat(input.value) || 0;
        });
    } else {
        const bdRecvInputs = document.querySelectorAll('#assorted_breakdown_body .bd-qty-recv');
        bdRecvInputs.forEach(input => {
            newlyReceiving += parseFloat(input.value) || 0;
        });
    }

    const liveReceived = initialReceived + newlyReceiving;
    const liveRemaining = Math.max(0, totalOrdered - liveReceived);

    const qtyReceivedElem = document.getElementById('receive_qty_received');
    if (qtyReceivedElem) qtyReceivedElem.textContent = liveReceived;

    const qtyRemainingElem = document.getElementById('receive_qty_remaining');
    if (qtyRemainingElem) qtyRemainingElem.textContent = liveRemaining;
}

function updateReturnReasonVisibility() {
    const reasonGroup = document.getElementById('return_reason_group');
    const reasonInput = document.getElementById('return_reason');
    if (!reasonGroup) return;
    const anyReturned = Array.from(document.querySelectorAll('input[name="quantity_returned[]"]')).some(i => (parseFloat(i.value) || 0) > 0);
    if (anyReturned) {
        reasonGroup.style.display = 'block';
        if (reasonInput) reasonInput.required = true;
    } else {
        reasonGroup.style.display = 'none';
        if (reasonInput) reasonInput.required = false;
    }
}

// Supplier lock: track the last selected supplier for PO cart
let _poLockedSupplierId = null;

document.addEventListener('DOMContentLoaded', function () {
    // Auto-dismiss alerts after 5 seconds
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.style.opacity = '0';
            alert.style.transition = 'opacity 0.5s';
            setTimeout(() => alert.remove(), 500);
        }, 5000);
    });

    // Add change listener for quantity input in Request PO modal
    const qtyInput = document.querySelector('#requestModal input[name="quantity"]');
    if (qtyInput) {
        qtyInput.addEventListener('input', updateTotalCost);
    }

    // Add change listener for cost_price input in Request PO modal
    const costInput = document.getElementById('cost_price');
    if (costInput) {
        costInput.addEventListener('input', updateTotalCost);
    }

    // Add change listener for variant select
    const variantSelect = document.getElementById('variant_select');
    if (variantSelect) {
        variantSelect.addEventListener('change', updateCostPrice);
    }

    // Supplier Lock: prevent changing supplier when cart has items
    const supplierSelect = document.getElementById('supplier_select');
    if (supplierSelect) {
        supplierSelect.addEventListener('change', function () {
            if (poCart.length > 0 && _poLockedSupplierId !== null && this.value !== _poLockedSupplierId) {
                alert('You cannot change the supplier while items are in the PO cart. Each PO must contain only 1 supplier. Please clear the cart first.');
                this.value = _poLockedSupplierId;
                return;
            }
            // Allow the change for quick-add supplier toggle
            toggleQuickAddSupplier(this);
        });
    }

    // PO modal password verification helpers
    let isVerifyingPOPassword = false;
    let poSubmitAllowed = false;

    function showPOAuthError(message) {
        const errorElem = document.getElementById('po_auth_error');
        if (!errorElem) return;
        errorElem.textContent = message;
        errorElem.style.display = 'block';
    }

    function clearPOAuthError() {
        const errorElem = document.getElementById('po_auth_error');
        if (!errorElem) return;
        errorElem.textContent = '';
        errorElem.style.display = 'none';
    }



    // Ensure PO cart fields are rebuilt and password is verified before submitting the PO form
    const requestForm = document.getElementById('poRequestForm');
    if (requestForm) {
        requestForm.addEventListener('submit', async function (event) {
            if (poSubmitAllowed) {
                poSubmitAllowed = false;
                return true;
            }

            event.preventDefault();
            clearPOModalError();

            if (poCart.length > 0) {
                renderPOCart();
            }

            if (!validatePOForm()) {
                return false;
            }

            const passwordInput = requestForm.querySelector('input[name="auth_password"]');
            const submitBtn = requestForm.querySelector('button[type="submit"]');
            const password = passwordInput ? passwordInput.value.trim() : '';

            if (!password) {
                showPOModalError('Please enter your password to confirm.');
                if (passwordInput) passwordInput.focus();
                return false;
            }

            if (isVerifyingPOPassword) {
                return false;
            }

            isVerifyingPOPassword = true;
            const originalButtonHtml = submitBtn ? submitBtn.innerHTML : '';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';
            }

            const verified = await verifyPOPassword(password);
            if (verified) {
                poSubmitAllowed = true;
                requestForm.submit();
            } else {
                showPOModalError('Wrong password. Please try again.');
                if (passwordInput) passwordInput.focus();
            }

            isVerifyingPOPassword = false;
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalButtonHtml;
            }

            return false;
        });

        const passwordInput = requestForm.querySelector('input[name="auth_password"]');
        if (passwordInput) {
            passwordInput.addEventListener('input', clearPOModalError);
        }
    }

    // Ensure PO receive fields are verified before submitting the receive stock form
    const receiveForm = document.getElementById('poReceiveForm');
    let receiveSubmitAllowed = false;
    let isVerifyingReceivePassword = false;

    if (receiveForm) {
        receiveForm.addEventListener('submit', async function (event) {
            if (receiveSubmitAllowed) {
                receiveSubmitAllowed = false;
                return true;
            }

            event.preventDefault();
            clearPOAuthError();

            // Re-validate and prepare assorted breakdown data if active
            if (!prepareReceiveSubmit()) {
                return false;
            }

            // --- Front-end Barcode Validation ---
            const rows = Array.from(receiveForm.querySelectorAll('#batch_receive_table tbody tr'));
            const barcodesUsed = new Set();
            for (const row of rows) {
                const recvInput = row.querySelector('input[name="quantity_received[]"]');
                const barcodeInput = row.querySelector('input[name="barcode[]"]');
                if (!recvInput || !barcodeInput) continue;

                const recvVal = parseFloat(recvInput.value) || 0;
                if (recvVal > 0) {
                    const barcodeVal = barcodeInput.value.trim();
                    if (!barcodeVal) {
                        showPOAuthError('Please enter a barcode for all items being received.');
                        barcodeInput.style.border = "1px solid #e74c3c";
                        barcodeInput.focus();
                        return false;
                    }
                    if (barcodesUsed.has(barcodeVal)) {
                        showPOAuthError(`Duplicate barcode detected: '${barcodeVal}' entered multiple times.`);
                        barcodeInput.style.border = "1px solid #e74c3c";
                        barcodeInput.focus();
                        return false;
                    }
                    barcodesUsed.add(barcodeVal);
                }
            }
            // -------------------------------------

            const passwordInput = receiveForm.querySelector('input[name="auth_password"]');
            const submitBtn = receiveForm.querySelector('button[type="submit"]');
            const password = passwordInput ? passwordInput.value.trim() : '';

            if (!password) {
                showPOAuthError('Please enter your password to confirm.');
                if (passwordInput) passwordInput.focus();
                return false;
            }

            if (isVerifyingReceivePassword) {
                return false;
            }

            isVerifyingReceivePassword = true;
            const originalButtonHtml = submitBtn ? submitBtn.innerHTML : '';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';
            }

            const verified = await verifyPOPassword(password);
            if (verified) {
                receiveSubmitAllowed = true;
                receiveForm.submit();
            } else {
                showPOAuthError('Wrong password. Please try again.');
                if (passwordInput) passwordInput.focus();
            }

            isVerifyingReceivePassword = false;
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalButtonHtml;
            }

            return false;
        });

        const passwordInput = receiveForm.querySelector('input[name="auth_password"]');
        if (passwordInput) {
            passwordInput.addEventListener('input', clearPOAuthError);
        }
    }

    // Initialize PO Cart when modal opens
    const requestBtn = document.querySelector('.btn-primary[onclick*="openRequestModal"]');
    if (requestBtn) {
        requestBtn.addEventListener('click', function () {
            resetPOCart();
            _poLockedSupplierId = null;
        });
    }
});

/**
 * Auto-fill Size as "One Size" if selected category is Bag / contains bag
 */
function handleCategoryAutoFillSize(selectElem) {
    if (!selectElem) return;
    const selectedOption = selectElem.options[selectElem.selectedIndex];
    const customCategory = document.getElementById('new_product_category_name');
    const selectedText = (selectElem.value === 'new' && customCategory
        ? customCategory.value
        : (selectedOption ? (selectedOption.getAttribute('data-name') || selectedOption.text) : '')).trim().toLowerCase();

    if (selectedText.includes('bag')) {
        const sizeInput = document.getElementById('new_product_size');
        if (sizeInput) {
            sizeInput.value = 'One Size';
        }
    }
}

function toggleNewCategoryInput(selectElem) {
    const input = document.getElementById('new_product_category_name');
    const status = document.getElementById('new_product_category_status');
    if (!input || !selectElem) return;
    const showInput = selectElem.value === 'new';
    input.style.display = showInput ? 'block' : 'none';
    input.required = showInput;
    if (!showInput) {
        input.value = '';
        if (status) {
            status.style.display = 'none';
            status.textContent = '';
        }
    }
}

function resolveExistingPOCategory(input) {
    const select = document.getElementById('new_product_category_id');
    const status = document.getElementById('new_product_category_status');
    if (!select || !input || !input.value.trim()) return;

    const normalizedName = input.value.trim().toLocaleLowerCase();
    const existing = Array.from(select.options).find(option =>
        option.value && option.value !== 'new'
        && option.text.trim().toLocaleLowerCase() === normalizedName
    );

    if (existing) {
        select.value = existing.value;
        input.value = '';
        toggleNewCategoryInput(select);
        if (status) {
            status.textContent = `Using existing category: ${existing.text.trim()}.`;
            status.style.color = '#16a34a';
            status.style.display = 'block';
        }
        handleCategoryAutoFillSize(select);
    }
}

/**
 * PO Cart Management
 */
let poCart = [];

function toggleQuickAddProduct(select) {
    const fields = document.getElementById('quick_add_product_fields');
    const costInput = document.getElementById('cost_price');

    if (select.value === 'new') {
        fields.style.display = 'block';
        costInput.value = '';
        updateTotalCost();
    } else {
        fields.style.display = 'none';
        // Pre-fill cost from variant data but keep editable
        updateCostPrice();
    }
}

function toggleQuickAddSupplier(select) {
    const fields = document.getElementById('quick_add_supplier_fields');
    const isNewSupplier = select.value === 'new';
    if (isNewSupplier) {
        fields.style.display = 'block';
    } else {
        fields.style.display = 'none';
    }
    ['new_supplier_name', 'new_supplier_contact', 'new_supplier_email', 'new_supplier_address'].forEach(id => {
        const input = document.getElementById(id);
        if (input) {
            input.disabled = !isNewSupplier;
            if (id === 'new_supplier_name' || id === 'new_supplier_contact'
                || id === 'new_supplier_email' || id === 'new_supplier_address') {
                input.required = isNewSupplier;
            }
        }
    });
}

const poSupplierValidationState = { name: 'idle', contact: 'idle', email: 'idle' };
const poSupplierValidationValues = { name: '', contact: '', email: '' };
const poSupplierValidationTimers = {};
const poSupplierValidationRequests = { name: 0, email: 0 };

function showPOSupplierFieldState(field, state, message) {
    const status = document.getElementById(`new_supplier_${field}_status`);
    if (!status) return;
    poSupplierValidationState[field] = state;
    status.textContent = message || '';
    status.style.display = message ? 'block' : 'none';
    status.style.color = state === 'valid' ? '#16a34a' : (state === 'pending' ? '#64748b' : '#dc2626');
}

function checkPOSupplierUnique(field, immediate = false) {
    const input = document.getElementById(`new_supplier_${field}`);
    if (!input) return;
    const value = input.value.trim();
    clearTimeout(poSupplierValidationTimers[field]);

    if (!value) {
        poSupplierValidationValues[field] = '';
        showPOSupplierFieldState(field, 'idle', '');
        return;
    }
    if (field === 'email'
        && (!input.validity.valid || !/@(gmail|yahoo)\.com$/i.test(value))) {
        showPOSupplierFieldState(field, 'invalid', 'Enter a valid @gmail.com or @yahoo.com email address.');
        return;
    }

    const requestId = ++poSupplierValidationRequests[field];
    poSupplierValidationValues[field] = value;
    showPOSupplierFieldState(field, 'pending', 'Checking availability...');

    const runCheck = () => {
        const params = new URLSearchParams({ ajax: 'check_supplier_field', field, value });
        fetch(`purchase_orders.php?${params.toString()}`, {
            credentials: 'same-origin',
            cache: 'no-store'
        })
            .then(response => {
                if (!response.ok) throw new Error('Supplier validation request failed.');
                return response.json();
            })
            .then(result => {
                if (requestId !== poSupplierValidationRequests[field]
                    || input.value.trim() !== value) return;
                if (typeof result.available !== 'boolean') {
                    throw new Error(result.message || 'Supplier validation response was invalid.');
                }
                showPOSupplierFieldState(
                    field,
                    result.available ? 'valid' : 'invalid',
                    result.available
                        ? (field === 'name' ? 'Supplier name is available.' : 'Email is available.')
                        : (field === 'name' ? 'This supplier name already exists.' : 'This email is already in use.')
                );
            })
            .catch(error => {
                if (requestId !== poSupplierValidationRequests[field]) return;
                console.error('Supplier uniqueness check failed:', error);
                showPOSupplierFieldState(field, 'invalid', 'Could not verify uniqueness. Please try again.');
            });
    };

    if (immediate) runCheck();
    else poSupplierValidationTimers[field] = setTimeout(runCheck, 350);
}

function validatePOSupplierContact() {
    const input = document.getElementById('new_supplier_contact');
    if (!input) return false;
    const value = input.value.trim();
    poSupplierValidationValues.contact = value;
    if (/^639\d{9}$/.test(value)) {
        showPOSupplierFieldState('contact', 'valid', 'Contact number is valid.');
        return true;
    }
    showPOSupplierFieldState('contact', 'invalid', 'Must start with 639 and contain exactly 12 digits.');
    return false;
}

function bindPOSupplierValidation() {
    const name = document.getElementById('new_supplier_name');
    const contact = document.getElementById('new_supplier_contact');
    const email = document.getElementById('new_supplier_email');
    if (name) {
        name.addEventListener('input', () => checkPOSupplierUnique('name'));
        name.addEventListener('blur', () => checkPOSupplierUnique('name', true));
    }
    if (contact) {
        contact.addEventListener('input', validatePOSupplierContact);
        contact.addEventListener('blur', validatePOSupplierContact);
    }
    if (email) {
        email.addEventListener('input', () => checkPOSupplierUnique('email'));
        email.addEventListener('blur', () => {
            if (email.value.trim()) checkPOSupplierUnique('email', true);
            else showPOSupplierFieldState('email', 'idle', '');
        });
    }
}

bindPOSupplierValidation();

function addToPOCart() {
    const variantSelect = document.getElementById('variant_select');
    const qtyInput = document.querySelector('#requestModal input[name="quantity"]');
    const costInput = document.getElementById('cost_price');
    const supplierSelect = document.getElementById('supplier_select');

    // Validate supplier is selected first
    if (!supplierSelect || !supplierSelect.value) {
        alert('Please select a supplier before adding items to the cart.');
        return;
    }

    let variantId = variantSelect.value;
    let productName = '';
    let sku = '';
    let isNew = false;
    let newDetails = null;

    if (!variantId || !qtyInput.value || parseFloat(qtyInput.value) <= 0) {
        alert('Please select a product and enter a valid quantity.');
        return;
    }

    if (parseFloat(costInput.value) < 0) {
        alert('Cost price cannot be negative.');
        return;
    }

    if (variantId === 'new') {
        const newName = document.getElementById('new_product_name').value.trim();
        const newBrand = document.getElementById('new_product_brand').value.trim();
        const newCat = document.getElementById('new_product_category_id').value;
        const newCategoryName = document.getElementById('new_product_category_name').value.trim();
        const newColor = document.getElementById('new_product_color').value.trim();
        const newSize = document.getElementById('new_product_size').value.trim();

        if (!newName || !newBrand || !newCat || (newCat === 'new' && !newCategoryName) || !newColor || !newSize) {
            alert('Please fill in all NEW product details (Name, Brand, Category, Color, Size).');
            return;
        }

        productName = newName;
        sku = 'NEW-' + newBrand.substring(0, 3).toUpperCase();
        isNew = true;

        const totalQty = parseFloat(qtyInput.value);
        const costVal = parseFloat(costInput.value) || 0;
        const colors = newColor.split(',').map(c => c.trim()).filter(Boolean);

        _poLockedSupplierId = supplierSelect.value;

        if (colors.length > 1) {
            const baseOrd = Math.floor(totalQty / colors.length);
            const remOrd = totalQty % colors.length;

            colors.forEach((col, idx) => {
                const itemQty = baseOrd + (idx < remOrd ? 1 : 0);
                const item = {
                    variant_id: 'new',
                    sku: sku + '-' + col.substring(0, 3).toUpperCase(),
                    product_name: productName,
                    quantity: itemQty,
                    cost_price: costVal,
                    total_cost: itemQty * costVal,
                    is_new: true,
                    new_details: {
                        name: newName,
                        brand: newBrand,
                        category_id: newCat,
                        category_name: newCategoryName,
                        color: col,
                        size: newSize
                    }
                };
                poCart.push(item);
            });
        } else {
            const item = {
                variant_id: variantId,
                sku: sku,
                product_name: productName,
                quantity: totalQty,
                cost_price: costVal,
                total_cost: totalQty * costVal,
                is_new: isNew,
                new_details: {
                    name: newName,
                    brand: newBrand,
                    category_id: newCat,
                    category_name: newCategoryName,
                    color: newColor,
                    size: newSize
                }
            };
            poCart.push(item);
        }
    } else {
        const selectedOption = variantSelect.options[variantSelect.selectedIndex];
        sku = selectedOption.getAttribute('data-sku');
        productName = selectedOption.text.split('(')[0].trim();

        const item = {
            variant_id: variantId,
            sku: sku,
            product_name: productName,
            quantity: parseFloat(qtyInput.value),
            cost_price: parseFloat(costInput.value) || 0,
            is_new: false,
            new_details: null
        };
        item.total_cost = item.quantity * item.cost_price;

        _poLockedSupplierId = supplierSelect.value;

        const existingIndex = poCart.findIndex(i => i.variant_id === item.variant_id);
        if (existingIndex > -1) {
            if (confirm('This variant is already in the list. Do you want to add the quantities together?')) {
                poCart[existingIndex].quantity += item.quantity;
                poCart[existingIndex].total_cost = poCart[existingIndex].quantity * poCart[existingIndex].cost_price;
                renderPOCart();
                return;
            }
        }
        poCart.push(item);
    }

    // Reset inputs
    variantSelect.value = '';
    document.getElementById('quick_add_product_fields').style.display = 'none';
    document.getElementById('new_product_name').value = '';
    document.getElementById('new_product_brand').value = '';
    document.getElementById('new_product_category_id').value = '';
    document.getElementById('new_product_color').value = '';
    document.getElementById('new_product_size').value = '';

    qtyInput.value = '';
    costInput.value = '';
    const totalDisplay = document.getElementById('total_cost_display');
    if (totalDisplay) totalDisplay.style.display = 'none';

    renderPOCart();
}

function removePOCartItem(index) {
    poCart.splice(index, 1);
    renderPOCart();
}

function renderPOCart() {
    const cartBody = document.getElementById('po_cart_body');
    const cartFooter = document.getElementById('po_cart_footer');
    const batchTotalDisplay = document.getElementById('po_batch_total');
    const submitBtn = document.getElementById('submit_batch_po');
    const hiddenInputs = document.getElementById('hidden_cart_inputs');

    if (!cartBody) return;

    if (poCart.length === 0) {
        cartBody.innerHTML = '<tr><td colspan="4" style="text-align: center; color: var(--text-secondary); padding: 20px;">No items added yet.</td></tr>';
        if (cartFooter) cartFooter.style.display = 'none';
        if (hiddenInputs) hiddenInputs.innerHTML = '';
        // Unlock supplier when cart is emptied
        _poLockedSupplierId = null;
        return;
    }

    let html = '';
    let batchTotal = 0;

    poCart.forEach((item, index) => {
        batchTotal += item.total_cost;
        const nameDisplay = item.is_new ? `<span class="badge" style="background:var(--primary-color); color:white; font-size:0.6rem; padding:2px 4px; margin-right:5px;">NEW</span> ${item.product_name}` : item.product_name;

        html += `
            <tr style="border-bottom: 1px solid var(--border-color);">
                <td style="padding: 8px;">
                    <small style="color: var(--text-secondary);">${item.sku}</small><br>
                    <strong>${nameDisplay}</strong>
                </td>
                <td style="padding: 8px; text-align: center;">${item.quantity}</td>
                <td style="padding: 8px; text-align: right;">₱${item.total_cost.toLocaleString('en-US', { minimumFractionDigits: 2 })}</td>
                <td style="padding: 8px; text-align: center;">
                    <button type="button" onclick="removePOCartItem(${index})" class="btn btn-sm btn-danger" style="padding: 2px 6px;">
                        <i class="fas fa-trash"></i>
                    </button>
                </td>
            </tr>
        `;
    });

    cartBody.innerHTML = html;
    if (batchTotalDisplay) batchTotalDisplay.textContent = batchTotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    if (cartFooter) cartFooter.style.display = 'block';
    if (submitBtn) submitBtn.disabled = false;

    const poCartDataInput = document.getElementById('po_cart_data');
    if (poCartDataInput) {
        poCartDataInput.value = JSON.stringify(poCart);
    }

    if (hiddenInputs) {
        hiddenInputs.innerHTML = '';

        const appendHiddenInput = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            hiddenInputs.appendChild(input);
        };

        poCart.forEach(item => {
            appendHiddenInput('variant_ids[]', item.variant_id);
            appendHiddenInput('quantities[]', item.quantity);
            appendHiddenInput('cost_prices[]', item.cost_price);
            appendHiddenInput('is_new_product[]', item.is_new ? 1 : 0);

            if (item.is_new && item.new_details) {
                appendHiddenInput('new_product_names[]', item.new_details.name);
                appendHiddenInput('new_product_brands[]', item.new_details.brand);
                appendHiddenInput('new_product_categories[]', item.new_details.category_id);
                appendHiddenInput('new_product_category_names[]', item.new_details.category_name || '');
                appendHiddenInput('new_product_colors[]', item.new_details.color);
                appendHiddenInput('new_product_sizes[]', item.new_details.size);
            }
        });

        appendHiddenInput('po_cart_mode', '1');
    }
}

/**
 * Close modal when clicking outside
 */
window.addEventListener('click', function (event) {
    const requestModal = document.getElementById('requestModal');
    const receiveModal = document.getElementById('receiveModal');
    const rejectModal = document.getElementById('rejectModal');
    const passwordModal = document.getElementById('passwordConfirmModal');
    const successModal = document.getElementById('poSuccessModal');

    if (event.target === requestModal) {
        closeRequestModal();
    }
    if (event.target === receiveModal) {
        closeReceiveModal();
    }
    if (event.target === rejectModal) {
        closeRejectModal();
    }
    if (event.target === passwordModal) {
        closePasswordConfirmModal();
    }
    if (event.target === successModal) {
        successModal.style.display = 'none';
    }
});

// ESC key to close PO modals
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        closeRequestModal();
        closeReceiveModal();
        closeRejectModal();
        closePasswordConfirmModal();
        const successModal = document.getElementById('poSuccessModal');
        if (successModal) successModal.style.display = 'none';
    }
});

console.log('Purchase Orders functionality loaded');






// ============================================
// SALES PAGE FUNCTIONALITY
// ============================================

/**
 * Update filter and reload page
 */
function updateFilter(filterType, value) {
    const form = document.getElementById('filterForm');
    if (!form) return;

    if (filterType === 'status') {
        const statusInput = document.getElementById('status_filter');
        if (statusInput) {
            statusInput.value = value;
        }
    }

    form.submit();
}

/**
 * Print receipt for a sale
 */
function printReceipt(saleId) {
    // Open sale details in new window for printing
    const url = 'sales.php?view=' + saleId;

    // If we're already viewing the sale, just print
    if (document.getElementById('saleDetailsModal')) {
        window.print();
    } else {
        // Open in new window
        const printWindow = window.open(url, 'Print Receipt', 'width=800,height=600');

        // Wait for load then print
        if (printWindow) {
            printWindow.addEventListener('load', function () {
                setTimeout(() => {
                    printWindow.print();
                }, 500);
            });
        }
    }
}

/**
 * Export sales to Excel
 */
function exportSalesToExcel() {
    const table = document.querySelector('.card table');

    if (!table) {
        alert('No data available to export');
        return;
    }

    // Get current filters
    const urlParams = new URLSearchParams(window.location.search);
    const filters = {
        status: urlParams.get('status') || 'all',
        payment: urlParams.get('payment') || 'all',
        type: urlParams.get('type') || 'all',
        date_from: urlParams.get('date_from') || '',
        date_to: urlParams.get('date_to') || ''
    };

    // Build filename
    let filename = 'Sales_Report';
    if (filters.date_from && filters.date_to) {
        filename += '_' + filters.date_from + '_to_' + filters.date_to;
    } else if (filters.date_from) {
        filename += '_from_' + filters.date_from;
    }
    filename += '.xls';

    // Create Excel format
    let html = '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
    html += '<head>';
    html += '<meta charset="UTF-8">';
    html += '<xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>';
    html += '<x:Name>Sales Report</x:Name>';
    html += '<x:WorksheetOptions><x:Print><x:ValidPrinterInfo/></x:Print></x:WorksheetOptions>';
    html += '</x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml>';
    html += '</head>';
    html += '<body>';

    // Add header
    html += '<h2>Sales Report - Kicks on the South</h2>';
    if (filters.date_from || filters.date_to) {
        html += '<p>Period: ';
        if (filters.date_from) html += 'From ' + filters.date_from + ' ';
        if (filters.date_to) html += 'To ' + filters.date_to;
        html += '</p>';
    }
    html += '<br/>';

    // Clone and clean table
    const clonedTable = table.cloneNode(true);

    // Remove action buttons column
    const actionHeaders = clonedTable.querySelectorAll('th:last-child');
    actionHeaders.forEach(th => th.remove());

    const actionCells = clonedTable.querySelectorAll('td:last-child');
    actionCells.forEach(td => td.remove());

    html += clonedTable.outerHTML;
    html += '</body></html>';

    // Download
    const blob = new Blob([html], { type: 'application/vnd.ms-excel' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
}

/**
 * Quick date range selection
 */
function setDateRange(range) {
    const form = document.getElementById('filterForm');
    if (!form) return;

    const dateFrom = form.querySelector('input[name="date_from"]');
    const dateTo = form.querySelector('input[name="date_to"]');

    if (!dateFrom || !dateTo) return;

    const today = new Date();
    const from = new Date();

    switch (range) {
        case 'today':
            from.setDate(today.getDate());
            break;
        case 'yesterday':
            from.setDate(today.getDate() - 1);
            today.setDate(today.getDate() - 1);
            break;
        case 'week':
            from.setDate(today.getDate() - 7);
            break;
        case 'month':
            from.setMonth(today.getMonth() - 1);
            break;
        case 'this_month':
            from.setDate(1);
            break;
    }

    dateFrom.value = formatDate(from);
    dateTo.value = formatDate(today);

    form.submit();
}

/**
 * Format date to YYYY-MM-DD
 */
function formatDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

/**
 * Clear all filters
 */
function clearFilters() {
    window.location.href = 'sales.php';
}

// ============================================
// EVENT LISTENERS FOR SALES PAGE
// ============================================

document.addEventListener('DOMContentLoaded', function () {
    // Auto-dismiss alerts
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.style.opacity = '0';
            alert.style.transition = 'opacity 0.5s';
            setTimeout(() => alert.remove(), 500);
        }, 5000);
    });

    // Add keyboard shortcuts
    document.addEventListener('keydown', function (e) {
        // Ctrl/Cmd + P for print (when viewing sale)
        if ((e.ctrlKey || e.metaKey) && e.key === 'p') {
            const modal = document.getElementById('saleDetailsModal');
            if (modal && modal.style.display === 'block') {
                e.preventDefault();
                window.print();
            }
        }

        // ESC to close modal
        if (e.key === 'Escape') {
            const modal = document.getElementById('saleDetailsModal');
            if (modal && modal.style.display === 'block') {
                window.location.href = 'sales.php';
            }
        }
    });

    // Enhance number formatting
    document.querySelectorAll('.number').forEach(el => {
        const value = parseFloat(el.textContent.replace(/[₱,]/g, ''));
        if (!isNaN(value)) {
            el.style.fontVariantNumeric = 'tabular-nums';
        }
    });
});

/**
 * Calculate sales summary
 */
function calculateSalesSummary() {
    const rows = document.querySelectorAll('.card tbody tr');
    let total = 0;
    let count = 0;

    rows.forEach(row => {
        if (row.style.display !== 'none') {
            const amountText = row.cells[5]?.textContent || '0';
            const amount = parseFloat(amountText.replace(/[₱,]/g, ''));
            if (!isNaN(amount)) {
                total += amount;
                count++;
            }
        }
    });

    return {
        count: count,
        total: total
    };
}

/**
 * Highlight today's sales
 */
function highlightTodaySales() {
    const today = new Date().toISOString().split('T')[0];
    const rows = document.querySelectorAll('.card tbody tr');

    rows.forEach(row => {
        const dateCell = row.cells[1];
        if (dateCell) {
            const dateText = dateCell.textContent;
            if (dateText.includes(formatTodayDate())) {
                row.style.backgroundColor = '#fff3cd';
            }
        }
    });
}

/**
 * Format today's date for comparison
 */
function formatTodayDate() {
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const today = new Date();
    return months[today.getMonth()] + ' ' + String(today.getDate()).padStart(2, '0') + ', ' + today.getFullYear();
}

console.log('Sales page functionality loaded');



// ============================================
// SUPPLIER MANAGEMENT FUNCTIONALITY
// ============================================

/**
 * Open Add Supplier Modal
 */
function openAddModal() {
    const modal = document.getElementById('addModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
}

/**
 * Close Add Supplier Modal
 */
function closeAddModal() {
    const modal = document.getElementById('addModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';

        // Reset form
        const form = modal.querySelector('form');
        if (form) form.reset();
    }
}

/**
 * Open Edit Supplier Modal
 */
function openEditModal() {
    const modal = document.getElementById('editModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
}

/**
 * Close Edit Supplier Modal
 */
function closeEditModal() {
    const modal = document.getElementById('editModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';

        // Reset form
        const form = document.getElementById('editForm');
        if (form) form.reset();
    }
}

/**
 * Edit Supplier - Load data into modal
 */
function editSupplier(supplierId) {
    // Find supplier data
    const supplier = suppliersData.find(s => s.Supplier_ID == supplierId);

    if (!supplier) {
        alert('Supplier not found!');
        return;
    }

    // Fill form fields
    document.getElementById('edit_supplier_id').value = supplier.Supplier_ID;
    document.getElementById('edit_supplier_name').value = supplier.Supplier_Name;
    document.getElementById('edit_contact_number').value = supplier.Contact_Number || '';
    document.getElementById('edit_email').value = supplier.Email || '';
    document.getElementById('edit_address').value = supplier.Address || '';

    // Open modal
    openEditModal();
}

/**
 * Delete Supplier
 */
function deleteSupplier(supplierId, supplierName, totalOrders) {
    if (totalOrders > 0) {
        alert(`Cannot delete "${supplierName}".\n\nThis supplier has ${totalOrders} purchase order(s).\n\nYou must delete or reassign all purchase orders before deleting the supplier.`);
        return;
    }

    if (confirm(`Are you sure you want to delete "${supplierName}"?\n\nThis action cannot be undone.`)) {
        document.getElementById('delete_supplier_id').value = supplierId;
        document.getElementById('deleteForm').submit();
    }
}

/**
 * Close View Modal
 */

/**
 * Close View Modal
 */
function closeViewModal() {
    const modal = document.getElementById('viewModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';
    }
}

/**
 * Validate Supplier Form
 */
function validateSupplierForm() {
    const name = document.querySelector('#addModal input[name="supplier_name"]');
    const contact = document.querySelector('#addModal input[name="contact_number"]');
    const email = document.querySelector('#addModal input[name="email"]');
    const address = document.querySelector('#addModal textarea[name="address"]');

    if (!name.value.trim()) {
        alert('Supplier Name is required!');
        name.focus();
        return false;
    }
    if (!contact.value.trim()) {
        alert('Contact Number is required!');
        contact.focus();
        return false;
    }
    if (!email.value.trim()) {
        alert('Email Address is required!');
        email.focus();
        return false;
    }
    if (!address.value.trim()) {
        alert('Supplier Address is required!');
        address.focus();
        return false;
    }

    return true;
}

/**
 * Escape HTML to prevent XSS
 */
function escapeHtml(text) {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

/**
 * Format date
 */
function formatDate(dateString) {
    if (!dateString) return 'N/A';
    const date = new Date(dateString);
    const options = { year: 'numeric', month: 'short', day: 'numeric' };
    return date.toLocaleDateString('en-US', options);
}

/**
 * Format number with commas
 */
function formatNumber(number) {
    if (!number) return '0.00';
    return parseFloat(number).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

/**
 * Export suppliers to Excel
 */
function exportSuppliersToExcel() {
    const table = document.querySelector('.card table');

    if (!table) {
        alert('No data available to export');
        return;
    }

    // Create Excel format
    let html = '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
    html += '<head>';
    html += '<meta charset="UTF-8">';
    html += '<xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>';
    html += '<x:Name>Suppliers</x:Name>';
    html += '<x:WorksheetOptions><x:Print><x:ValidPrinterInfo/></x:Print></x:WorksheetOptions>';
    html += '</x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml>';
    html += '</head>';
    html += '<body>';

    // Add header
    html += '<h2>Supplier List - Kicks on the South</h2>';
    html += '<p>Generated: ' + new Date().toLocaleDateString() + '</p>';
    html += '<br/>';

    // Clone and clean table
    const clonedTable = table.cloneNode(true);

    // Remove action buttons column
    const actionHeaders = clonedTable.querySelectorAll('th:last-child');
    actionHeaders.forEach(th => th.remove());

    const actionCells = clonedTable.querySelectorAll('td:last-child');
    actionCells.forEach(td => td.remove());

    html += clonedTable.outerHTML;
    html += '</body></html>';

    // Download
    const blob = new Blob([html], { type: 'application/vnd.ms-excel' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    const date = new Date().toISOString().split('T')[0];

    a.href = url;
    a.download = 'Suppliers_' + date + '.xls';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
}

// ============================================
// EVENT LISTENERS FOR SUPPLIER PAGE
// ============================================

document.addEventListener('DOMContentLoaded', function () {
    // Auto-dismiss alerts
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.style.opacity = '0';
            alert.style.transition = 'opacity 0.5s';
            setTimeout(() => alert.remove(), 500);
        }, 5000);
    });

    // Close modals on outside click
    window.addEventListener('click', function (event) {
        const addModal = document.getElementById('addModal');
        const editModal = document.getElementById('editModal');
        const viewModal = document.getElementById('viewModal');

        if (event.target === addModal) {
            closeAddModal();
        }
        if (event.target === editModal) {
            closeEditModal();
        }
        if (event.target === viewModal) {
            closeViewModal();
        }
    });

    // ESC key to close modals
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeAddModal();
            closeEditModal();
            closeViewModal();
        }
    });

    // Keyboard shortcuts
    document.addEventListener('keydown', function (e) {
        // Ctrl/Cmd + N - New Supplier
        if ((e.ctrlKey || e.metaKey) && e.key === 'n') {
            e.preventDefault();
            const addBtn = document.querySelector('.btn-primary[onclick*="openAddModal"]');
            if (addBtn) {
                openAddModal();
            }
        }
    });
});


// ========================================
// PURCHASE ORDER PAGE FUNCTIONS
// ========================================

// Note: openRequestModal, closeRequestModal, and updateCostPrice are defined at the top of this file.

function updateTotalCost() {
    const qtyInput = document.querySelector('input[name="quantity"]');
    const costInput = document.getElementById('cost_price');
    const totalDisplay = document.getElementById('total_cost_display');
    const totalValue = document.getElementById('total_cost_value');

    if (qtyInput && costInput && totalDisplay && totalValue) {
        const qty = parseFloat(qtyInput.value) || 0;
        const cost = parseFloat(costInput.value) || 0;
        const total = qty * cost;

        if (total > 0) {
            totalValue.textContent = total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            totalDisplay.style.display = 'block';
        } else {
            totalDisplay.style.display = 'none';
        }
    }
}

/**
 * Dual-mode PO Form Validation:
 * - If cart has items: submit cart data (batch mode)
 * - If cart is empty: validate and submit single product inputs (direct mode)
 */
function validatePOForm() {
    clearPOModalError();
    const supplierSelect = document.getElementById('supplier_select');

    // Always require a supplier
    if (!supplierSelect || !supplierSelect.value) {
        showPOModalError('Please select a supplier.');
        return false;
    }

    // Validate new supplier details if 'new' is selected
    if (supplierSelect.value === 'new') {
        const newSupName = document.getElementById('new_supplier_name').value.trim();
        if (!newSupName) {
            showPOModalError('Please enter the name of the new supplier.');
            return false;
        }
        const newSupAddress = document.getElementById('new_supplier_address');
        if (!newSupAddress || !newSupAddress.value.trim()) {
            showPOModalError('Please enter the address of the new supplier.');
            if (newSupAddress) newSupAddress.focus();
            return false;
        }
        const contact = document.getElementById('new_supplier_contact');
        const email = document.getElementById('new_supplier_email');
        validatePOSupplierContact();
        if (!email.value.trim()) {
            showPOModalError('Please enter the email address of the new supplier.');
            email.focus();
            return false;
        }
        if (poSupplierValidationState.name === 'invalid' && poSupplierValidationValues.name === newSupName) {
            const status = document.getElementById('new_supplier_name_status');
            showPOModalError(status && status.textContent
                ? status.textContent
                : 'Supplier name is already in use.');
            return false;
        }
        if (poSupplierValidationState.name !== 'valid' || poSupplierValidationValues.name !== newSupName) {
            checkPOSupplierUnique('name', true);
            showPOModalError('Please wait for the supplier name uniqueness check to finish.');
            return false;
        }
        if (poSupplierValidationState.contact !== 'valid'
            || poSupplierValidationValues.contact !== contact.value.trim()) {
            showPOModalError('Supplier contact must start with 639 and contain exactly 12 digits.');
            contact.focus();
            return false;
        }
        if (!/@(gmail|yahoo)\.com$/i.test(email.value.trim())) {
            showPOModalError('Supplier email must be a valid @gmail.com or @yahoo.com address.');
            email.focus();
            return false;
        }
        if (poSupplierValidationState.email === 'invalid'
            && poSupplierValidationValues.email === email.value.trim()) {
            const status = document.getElementById('new_supplier_email_status');
            showPOModalError(status && status.textContent
                ? status.textContent
                : 'Supplier email is already in use.');
            return false;
        }
        if (poSupplierValidationState.email !== 'valid'
            || poSupplierValidationValues.email !== email.value.trim()) {
            checkPOSupplierUnique('email', true);
            showPOModalError('Please wait for the supplier email uniqueness check to finish.');
            return false;
        }
    }

    // Expected delivery date validation (max 2 months from today)
    const expectedDateInput = document.getElementById('po_expected_date');
    if (expectedDateInput && expectedDateInput.value) {
        const expectedDate = new Date(expectedDateInput.value);
        expectedDate.setHours(0, 0, 0, 0);

        const today = new Date();
        today.setHours(0, 0, 0, 0);

        const maxDate = new Date(today);
        maxDate.setMonth(today.getMonth() + 2);

        if (expectedDate > maxDate) {
            const year = maxDate.getFullYear();
            const month = String(maxDate.getMonth() + 1).padStart(2, '0');
            const day = String(maxDate.getDate()).padStart(2, '0');
            const maxDateStr = `${year}-${month}-${day}`;

            showPOModalError(`Expected delivery date cannot exceed 2 months from today (max: ${maxDateStr}).`);
            expectedDateInput.focus();
            return false;
        }
    }

    // BATCH MODE: Cart has items, make sure cart fields are serialized before submit
    if (poCart.length > 0) {
        const hiddenInputs = document.getElementById('hidden_cart_inputs');
        if (hiddenInputs && hiddenInputs.children.length === 0) {
            renderPOCart();
        }
        return true;
    }

    // DIRECT MODE: Cart is empty, validate single product inputs
    const variantSelect = document.getElementById('variant_select');
    const qtyInput = document.querySelector('input[name="quantity"]');
    const costInput = document.getElementById('cost_price');

    if (!variantSelect || !variantSelect.value) {
        showPOModalError('Please select a product variant or add items to the cart.');
        return false;
    }

    // If variant is 'new', validate new product fields
    if (variantSelect.value === 'new') {
        const newName = document.getElementById('new_product_name').value.trim();
        const newBrand = document.getElementById('new_product_brand').value.trim();
        const newCat = document.getElementById('new_product_category_id').value;
        const newCategoryName = document.getElementById('new_product_category_name').value.trim();
        const newColor = document.getElementById('new_product_color').value.trim();
        const newSize = document.getElementById('new_product_size').value.trim();
        if (!newName || !newBrand || !newCat || (newCat === 'new' && !newCategoryName) || !newColor || !newSize) {
            showPOModalError('Please fill in all new product details (Name, Brand, Category, Color, Size).');
            return false;
        }
    }

    const qty = parseFloat(qtyInput ? qtyInput.value : 0);
    if (!qty || qty <= 0) {
        showPOModalError('Quantity must be greater than 0.');
        return false;
    }

    const cost = parseFloat(costInput ? costInput.value : 0);
    if (cost < 0) {
        showPOModalError('Cost price cannot be negative.');
        return false;
    }

    return true;
}

// Note: approvePO, cancelPO, openRejectModal, closeRejectModal, openReceiveModal, closeReceiveModal
// are defined above in the Purchase Orders section (they use the secure password confirmation modal).

// PO modal event listeners are handled in the Purchase Orders section above.
// ── Reports Analytics & Handlers ──
document.addEventListener('DOMContentLoaded', function () {
    // Print Button
    const printBtn = document.getElementById('printReportBtn');
    if (printBtn) {
        printBtn.addEventListener('click', function () {
            window.print();
        });
    }

    // Export to Excel Button
    const excelBtn = document.getElementById('exportExcelBtn');
    if (excelBtn) {
        excelBtn.addEventListener('click', function () {
            exportToExcel();
        });
    }

    // Z-Read Confirmation
    const generateZReadBtn = document.getElementById('generateZReadBtn');
    if (generateZReadBtn) {
        generateZReadBtn.addEventListener('click', function (e) {
            if (!confirm('Generate Z-Read and close ALL shifts for this day? This action is permanent for the daily record.')) {
                e.preventDefault();
            }
        });
    }
});

/**
 * Basic CSV Export Utility
 */
function exportToExcel() {
    const table = document.getElementById('reportTable');
    if (!table) return;

    let csv = [];
    const rows = table.querySelectorAll('tr');

    for (let i = 0; i < rows.length; i++) {
        let row = [];
        let cols = rows[i].querySelectorAll('td, th');

        for (let j = 0; j < cols.length; j++) {
            let text = cols[j].innerText.replace(/₱|,/g, '').trim();
            row.push('"' + text + '"');
        }
        csv.push(row.join(','));
    }

    const csvContent = "data:text/csv;charset=utf-8," + csv.join("\n");
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement("a");
    link.setAttribute("href", encodedUri);

    const reportType = new URLSearchParams(window.location.search).get('report_type') || 'report';
    link.setAttribute("download", `${reportType}_${new Date().toISOString().split('T')[0]}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

// ── Notification System ──
document.addEventListener('DOMContentLoaded', () => {
    const notifBell = document.getElementById('notifBell');
    const notifDropdown = document.getElementById('notifDropdown');

    if (notifBell) {
        notifBell.addEventListener('click', (e) => {
            e.stopPropagation();
            notifDropdown.classList.toggle('show');
            if (notifDropdown.classList.contains('show')) {
                fetchNotifications();
            }
        });

        document.addEventListener('click', () => {
            if (notifDropdown) notifDropdown.classList.remove('show');
        });

        if (notifDropdown) {
            notifDropdown.addEventListener('click', (e) => {
                e.stopPropagation();
            });
        }

        // Initial fetch and set interval
        fetchNotifications();
        setInterval(fetchNotifications, 60000); // Every minute
    }
});

function fetchNotifications() {
    fetch('fetch_notifications.php')
        .then(res => res.json())
        .then(data => {
            const countEl = document.getElementById('notifCount');
            const listEl = document.getElementById('notifList');

            if (countEl) {
                if (data.count > 0) {
                    countEl.textContent = data.count;
                    countEl.style.display = 'block';
                } else {
                    countEl.style.display = 'none';
                }
            }

            if (listEl) {
                if (data.notifications && data.notifications.length > 0) {
                    listEl.innerHTML = data.notifications.map(n => `
                        <div class="notif-item ${n.Is_Read == 0 ? 'unread' : ''}" onclick="markAsRead(${n.Notification_ID}, this)">
                            <div class="notif-message">${n.Message}</div>
                            <small class="notif-time">${new Date(n.Created_At).toLocaleString()}</small>
                        </div>
                    `).join('');
                } else {
                    listEl.innerHTML = '<div class="notif-empty">No new notifications</div>';
                }
            }
        });
}

function markAsRead(id, el) {
    if (el.classList.contains('unread')) {
        const fd = new FormData();
        fd.append('id', id);
        fetch('mark_notif_read.php', {
            method: 'POST',
            body: fd
        }).then(() => {
            el.classList.remove('unread');
            fetchNotifications(); // Refresh count
        });
    }
}


// ========================================
// STOCK DISTRIBUTION (BREAKDOWN)
// ========================================
currentProductVariants = []; // Note: declared above in receiving section
let distSourceStock = 0;

// ========================================
// RECEIVING BREAKDOWN (SPLIT RECEIPT)
// ========================================

function toggleReceiveBreakdown(checkbox) {
    const container = document.getElementById('receive_breakdown_container');
    const addRowBtn = document.getElementById('add_breakdown_row_btn');
    const validatorMsg = document.getElementById('breakdown_validator_msg');

    if (checkbox.checked) {
        container.style.display = 'block';
        addRowBtn.style.display = 'block';
        validatorMsg.style.display = 'block';
        if (container.children.length === 0) {
            addReceiveBreakdownRow();
        }
    } else {
        container.style.display = 'none';
        addRowBtn.style.display = 'none';
        validatorMsg.style.display = 'none';
    }
    updateReceiveBreakdownMax();
}

function addReceiveBreakdownRow() {
    const container = document.getElementById('receive_breakdown_container');
    const row = document.createElement('div');
    row.className = 'breakdown-row';
    row.style.cssText = 'display: flex; flex-direction: column; gap: 8px; margin-bottom: 12px; background: var(--bg-secondary); padding: 12px; border-radius: 8px; border: 1px solid var(--border-color);';

    const sizeInputHTML = receiveIsSizeAssorted
        ? `<input type="text" name="breakdown_sizes[]" placeholder="e.g. 36" style="width: 100%; border: 1px solid var(--border-color); border-radius: 4px; padding: 6px;" required>`
        : `<input type="text" name="breakdown_sizes[]" value="${receiveOriginalSize}" style="width: 100%; border: 1px solid var(--border-color); border-radius: 4px; padding: 6px; background-color: var(--bg-secondary); color: var(--text-secondary);" readonly class="readonly-input">`;

    const colorInputHTML = receiveIsColorAssorted
        ? `<input type="text" name="breakdown_colors[]" placeholder="e.g. White" style="width: 100%; border: 1px solid var(--border-color); border-radius: 4px; padding: 6px;" required>`
        : `<input type="text" name="breakdown_colors[]" value="${receiveOriginalColor}" style="width: 100%; border: 1px solid var(--border-color); border-radius: 4px; padding: 6px; background-color: var(--bg-secondary); color: var(--text-secondary);" readonly class="readonly-input">`;

    row.innerHTML = `
        <input type="hidden" name="breakdown_variant_ids[]" value="new">
        <div style="display: flex; gap: 10px; align-items: flex-end;">
            <div style="flex: 2;">
                <label style="font-size: 0.75rem; color: var(--text-secondary); display: block; margin-bottom: 3px; font-weight: 600;">Size *</label>
                ${sizeInputHTML}
            </div>
            <div style="flex: 2;">
                <label style="font-size: 0.75rem; color: var(--text-secondary); display: block; margin-bottom: 3px; font-weight: 600;">Color *</label>
                ${colorInputHTML}
            </div>
            <div style="flex: 1;">
                <label style="font-size: 0.75rem; color: var(--text-secondary); display: block; margin-bottom: 3px; font-weight: 600;">Qty *</label>
                <input type="number" name="breakdown_quantities[]" min="1" value="1" required style="width: 100%; border: 1px solid var(--border-color); border-radius: 4px; padding: 6px;" oninput="updateReceiveBreakdownMax()">
            </div>
            <button type="button" class="btn btn-sm btn-danger" onclick="this.parentElement.parentElement.remove(); updateReceiveBreakdownMax();" style="height: 38px;">
                <i class="fas fa-trash"></i>
            </button>
        </div>
    `;
    container.appendChild(row);
    updateReceiveBreakdownMax();
}



function updateReceiveBreakdownMax() {
    const useBreakdown = document.getElementById('use_breakdown').checked;
    const totalToReceive = parseInt(document.getElementById('receive_quantity').value) || 0;
    const qtyInputs = document.querySelectorAll('input[name="breakdown_quantities[]"]');
    const validatorMsg = document.getElementById('breakdown_validator_msg');
    const submitBtn = document.querySelector('#receiveModal button[type="submit"]');

    if (!useBreakdown) {
        if (validatorMsg) validatorMsg.style.display = 'none';
        if (submitBtn) submitBtn.disabled = false;
        return;
    }

    let currentTotal = 0;
    qtyInputs.forEach(input => {
        currentTotal += parseInt(input.value) || 0;
    });

    if (validatorMsg) {
        validatorMsg.style.display = 'block';
        if (currentTotal > totalToReceive) {
            validatorMsg.innerHTML = `<span style="color: #e74c3c;">⚠️ Breakdown total (${currentTotal}) exceeds Qty Receiving (${totalToReceive})!</span>`;
            if (submitBtn) submitBtn.disabled = true;
        } else if (currentTotal < totalToReceive) {
            validatorMsg.innerHTML = `<span style="color: #f39c12;">ℹ️ Breakdown total: ${currentTotal} / ${totalToReceive}. (Remaining: ${totalToReceive - currentTotal})</span>`;
            if (submitBtn) submitBtn.disabled = true;
        } else {
            validatorMsg.innerHTML = `<span style="color: #27ae60;">✅ Breakdown total matches Qty Receiving!</span>`;
            if (submitBtn) submitBtn.disabled = false;
        }
    }
}

// ============================================
// POS MANAGE ORDERS
// ============================================

window.viewSaleDetails = function (saleId) {
    const modal = document.getElementById('orderDetailsModal');
    const content = document.getElementById('orderDetailsContent');
    const orderNum = document.getElementById('modalOrderNum');

    orderNum.innerText = 'Loading...';
    content.innerHTML = `
        <div style="text-align: center; padding: 40px;">
            <i class="fas fa-spinner fa-spin" style="font-size: 32px; color: var(--accent-primary);"></i>
            <p style="margin-top: 15px; color: #64748b;">Retrieving order details...</p>
        </div>
    `;
    modal.style.display = 'block';

    fetch(`fetch_order_details.php?sale_id=${saleId}`, {
        credentials: 'include'
    })
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                content.innerHTML = `<div class="alert alert-danger">${data.error}</div>`;
                return;
            }

            const order = data.order;
            const items = data.items;
            orderNum.innerText = '#' + order.Transaction_Number;

            let riderHtml = '';
            if (order.Rider_Name) {
                riderHtml = `
                    <div style="background: #fff7ed; border: 1px solid #ffedd5; border-radius: 12px; padding: 16px; margin-bottom: 20px;">
                        <h4 style="margin: 0 0 12px 0; font-size: 14px; color: #ea580c; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-motorcycle"></i> Delivery Information
                        </h4>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 13px;">
                            <div><span style="color: #64748b;">Rider:</span> <strong style="color: #1e293b;">${order.Rider_Name}</strong></div>
                            <div><span style="color: #64748b;">Contact:</span> <strong style="color: #1e293b;">${order.Rider_Contact}</strong></div>
                            <div><span style="color: #64748b;">Vehicle:</span> <strong style="color: #1e293b;">${order.Rider_Vehicle || 'N/A'}</strong></div>
                            <div><span style="color: #64748b;">Est. Delivery:</span> <strong style="color: #1e293b;">${order.Est_Delivery_Time || 'N/A'}</strong></div>
                        </div>
                        ${order.Delivery_Notes ? `<div style="margin-top: 10px; font-size: 12px; font-style: italic; color: #9a3412; background: rgba(234, 88, 12, 0.05); padding: 8px; border-radius: 6px;">Notes: ${order.Delivery_Notes}</div>` : ''}
                    </div>
                `;
            }

            let itemsHtml = items.map(item => `
                <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #f1f5f9;">
                    <div style="flex: 1;">
                        <div style="font-weight: 600; color: #1e293b; font-size: 14px;">${item.Product_Name}</div>
                        <div style="font-size: 12px; color: #64748b;">${item.Brand} | ${item.Size || ''} ${item.Color_Name || ''}</div>
                    </div>
                    <div style="text-align: right; width: 100px;">
                        <div style="font-weight: 600; color: #1e293b;">₱${parseFloat(item.Subtotal).toLocaleString(undefined, { minimumFractionDigits: 2 })}</div>
                        <div style="font-size: 11px; color: #64748b;">${item.Quantity} x ₱${parseFloat(item.Price).toLocaleString()}</div>
                    </div>
                </div>
            `).join('');

            content.innerHTML = `
                <div style="display: flex; flex-direction: column; gap: 20px;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; background: #f8fafc; padding: 15px; border-radius: 12px;">
                        <div>
                            <div style="font-size: 12px; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Customer Info</div>
                            <div style="font-weight: 700; color: #1e293b; font-size: 16px;">${order.First_Name} ${order.Last_Name}</div>
                            <div style="font-size: 13px; color: #64748b; margin-top: 2px;"><i class="fas fa-phone" style="margin-right: 6px;"></i>${order.Contact_Number}</div>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-size: 12px; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Status</div>
                            <div class="status-badge ${order.Status.toLowerCase()}" style="padding: 4px 10px; font-size: 11px;">
                                <i class="fas fa-circle" style="font-size: 7px;"></i> ${order.Status.replace(/_/g, ' ')}
                            </div>
                        </div>
                    </div>

                    ${order.Delivery_Address ? `
                        <div>
                            <div style="font-size: 11px; color: #64748b; text-transform: uppercase; font-weight: 700; margin-bottom: 8px;">Delivery Address</div>
                            <div style="padding: 12px; background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; font-size: 13px; line-height: 1.5; color: #334155;">
                                <i class="fas fa-map-marker-alt" style="color: #ef4444; margin-right: 8px;"></i>${order.Delivery_Address}
                            </div>
                        </div>
                    ` : ''}

                    ${riderHtml}

                    <div>
                        <div style="font-size: 11px; color: #64748b; text-transform: uppercase; font-weight: 700; margin-bottom: 12px; border-bottom: 2px solid var(--accent-primary); width: fit-content; padding-bottom: 4px;">Order Summary</div>
                        <div style="display: flex; flex-direction: column;">
                            ${itemsHtml}
                        </div>
                    </div>

                    <div style="margin-top: 10px; padding-top: 15px; border-top: 2px dashed #e2e8f0;">
                         <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="color: #64748b; font-size: 14px;">Total Amount Paid</span>
                            <span style="font-size: 20px; font-weight: 800; color: var(--accent-primary);">₱${parseFloat(order.Total).toLocaleString(undefined, { minimumFractionDigits: 2 })}</span>
                        </div>
                    </div>
                </div>
            `;
        })
        .catch(err => {
            content.innerHTML = `<div class="alert alert-danger">Error loading order.</div>`;
            console.error(err);
        });
};

// Close modal when clicking X
const orderDetailsModalClose = document.querySelector('#orderDetailsModal .close');
if (orderDetailsModalClose) {
    orderDetailsModalClose.onclick = function () {
        const orderDetailsModal = document.getElementById('orderDetailsModal');
        if (orderDetailsModal) {
            orderDetailsModal.style.display = 'none';
        }
    };
}

window.promptUpdateOrderStatus = function (saleId, currentStatus) {
    const statuses = [
        'Payment Verification',
        'Payment Verified',
        'Re-upload Proof of Payment',
        'Cancelled',
        'Preparing Order',
        'Preparing to Ship',
        'Rider Assigned',
        'Out for Delivery',
        'Delivered',
        'Completed'
    ];
    let statusList = statuses.map((s, i) => `${i + 1}. ${s}`).join('\n');

    let choice = prompt(`Update status for Order #${saleId}.\nCurrent status: ${currentStatus}\n\nSelect new status:\n${statusList}\n\nEnter number (1-${statuses.length}):`);

    if (choice) {
        let index = parseInt(choice) - 1;
        if (index >= 0 && index < statuses.length) {
            updateOrderStatus(saleId, statuses[index]);
        } else {
            alert("Invalid choice.");
        }
    }
};

window.updateOrderStatus = function (saleId, newStatus, shippingFee = null) {
    if (newStatus === 'Out for Delivery' && shippingFee === null) {
        showPromptModal(
            "Enter shipping fee (Cash on Delivery) for this order:",
            "0",
            function (feeInput) {
                if (feeInput === null) return; // user cancelled

                let fee = parseFloat(feeInput);
                if (isNaN(fee) || fee < 0) {
                    showConfirmModal(
                        "Invalid shipping fee. Please enter a valid non-negative number.",
                        function () { },
                        { title: "Invalid Input", icon: "fa-exclamation-triangle", iconColor: "#e74c3c", okLabel: "OK" }
                    );
                    return;
                }
                updateOrderStatus(saleId, newStatus, fee);
            },
            {
                title: "Shipping Fee (COD)",
                subtitle: `Order #${saleId}`,
                icon: "fa-truck",
                inputType: "number",
                min: "0",
                step: "0.01"
            }
        );
        return;
    }

    let confirmMsg = `Are you sure you want to change order #${saleId} to ${newStatus}?`;
    if (newStatus === 'Out for Delivery' && shippingFee !== null) {
        confirmMsg = `Are you sure you want to change order #${saleId} to ${newStatus} with a shipping fee of ₱${parseFloat(shippingFee).toFixed(2)}?`;
    }

    showConfirmModal(
        confirmMsg,
        function () {
            const formData = new URLSearchParams();
            formData.append('sale_id', saleId);
            formData.append('status', newStatus);
            if (shippingFee !== null) {
                formData.append('shipping_fee', shippingFee);
            }

            fetch('update_order_status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        showToast("Status updated successfully!", "success");
                        setTimeout(() => {
                            window.location.href = 'POS.php?tab=orders';
                        }, 500);
                    } else {
                        showToast(data.error || "Failed to update order status", "error");
                    }
                }).catch(err => {
                    showToast("Network error updating status.", "error");
                    console.error(err);
                });
        },
        {
            title: "Update Order Status",
            icon: "fa-shipping-fast",
            iconColor: "#8b5cf6",
            okLabel: "Yes, Update Status",
            okIcon: "fa-check"
        }
    );
};

window.openDeliveryRetryModal = function (saleId) {
    const existing = document.getElementById('deliveryRetryModal');
    if (existing) existing.remove();

    const modal = document.createElement('div');
    modal.id = 'deliveryRetryModal';
    modal.style.cssText = 'position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.65);display:flex;align-items:center;justify-content:center;padding:16px;';
    modal.innerHTML = `
        <form id="deliveryRetryForm" style="width:100%;max-width:420px;background:var(--bg-card,#fff);padding:22px;border-radius:12px;box-sizing:border-box;box-shadow:0 12px 40px rgba(0,0,0,.35);">
            <h3 style="margin:0 0 16px;color:var(--text-primary,#111);">Re-attempt Delivery</h3>
            <div style="display:flex;flex-direction:column;gap:10px;">
                <label style="font-size:12px;font-weight:700;color:var(--text-secondary,#475569);">Rider Name *</label>
                <input name="rider_name" required placeholder="Full name" style="padding:10px;border:1px solid var(--border-color,#d1d5db);border-radius:6px;">
                <label style="font-size:12px;font-weight:700;color:var(--text-secondary,#475569);">Rider Contact *</label>
                <input name="rider_contact" required placeholder="09XX XXX XXXX" style="padding:10px;border:1px solid var(--border-color,#d1d5db);border-radius:6px;">
                <label style="font-size:12px;font-weight:700;color:var(--text-secondary,#475569);">Vehicle</label>
                <input name="rider_vehicle" placeholder="Vehicle info" style="padding:10px;border:1px solid var(--border-color,#d1d5db);border-radius:6px;">
                <label style="font-size:12px;font-weight:700;color:var(--text-secondary,#475569);">Shipping Fee (COD) *</label>
                <input name="shipping_fee" type="number" min="0" step="0.01" required placeholder="0.00" style="padding:10px;border:1px solid var(--border-color,#d1d5db);border-radius:6px;">
            </div>
            <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:18px;">
                <button type="button" id="deliveryRetryCancel" style="padding:10px 14px;border:1px solid var(--border-color,#d1d5db);background:transparent;color:var(--text-secondary,#475569);border-radius:6px;cursor:pointer;">Cancel</button>
                <button type="submit" style="padding:10px 14px;border:0;background:#3b82f6;color:#fff;border-radius:6px;font-weight:700;cursor:pointer;">Confirm Retry</button>
            </div>
        </form>`;
    document.body.appendChild(modal);

    document.getElementById('deliveryRetryCancel').addEventListener('click', () => modal.remove());
    document.getElementById('deliveryRetryForm').addEventListener('submit', function (event) {
        event.preventDefault();
        const form = event.currentTarget;
        const fee = parseFloat(form.shipping_fee.value);
        if (!Number.isFinite(fee) || fee < 0) return;

        const submitButton = form.querySelector('button[type="submit"]');
        submitButton.disabled = true;
        submitButton.textContent = 'Saving...';
        const payload = new URLSearchParams(new FormData(form));
        payload.set('sale_id', saleId);
        payload.set('status', 'Out for Delivery');
        payload.set('delivery_retry', '1');

        fetch('update_order_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: payload.toString(),
            credentials: 'include'
        })
            .then(response => response.json())
            .then(data => {
                if (!data.success) throw new Error(data.error || 'Failed to update delivery.');
                modal.remove();
                showToast('Delivery re-attempt scheduled successfully.', 'success');
                setTimeout(() => { window.location.href = 'POS.php?tab=orders'; }, 500);
            })
            .catch(error => {
                console.error('Delivery retry failed:', error);
                showToast(error.message, 'error');
                submitButton.disabled = false;
                submitButton.textContent = 'Confirm Retry';
            });
    });
};

window.cancelOrder = function (saleId) {
    showConfirmModal(
        'Cancel this order? All item stocks will be restored back to inventory.',
        function () {
            const fd = new URLSearchParams();
            fd.append('sale_id', saleId);
            fd.append('status', 'CANCELLED');

            fetch('update_order_status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: fd.toString(),
                credentials: 'include'
            })
                .then(r => r.json())
                .then(d => {
                    if (d.success) {
                        showToast('Order cancelled. Stock has been restored.', 'success');
                        setTimeout(() => window.location.href = 'POS.php?tab=orders', 800);
                    } else {
                        showToast(d.error || 'Failed to cancel order.', 'error');
                    }
                })
                .catch(() => showToast('Network error.', 'error'));
        },
        {
            title: 'Cancel Order',
            icon: 'fa-exclamation-triangle',
            iconColor: '#e74c3c',
            okLabel: 'Yes, Cancel Order',
            okIcon: 'fa-times'
        }
    );
};

function showCancelReasonModal(saleId, onConfirm) {
    let modal = document.getElementById('customCancelReasonModal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'customCancelReasonModal';
        modal.className = 'modal';
        modal.style.cssText = 'display:none; position:fixed; z-index:999999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.75); backdrop-filter:blur(8px); align-items:center; justify-content:center;';
        modal.innerHTML = `
            <div class="modal-content confirm-modal-content" style="max-width:380px !important; border-radius:16px; padding:22px 24px !important; background:var(--bg-card, #1e1e1e); border:1px solid var(--border-color, #333); box-shadow:0 20px 50px rgba(0,0,0,0.5); text-align:left;">
                <div style="display:flex; align-items:center; gap:12px; margin-bottom:14px;">
                    <div style="width:40px; height:40px; border-radius:10px; background:rgba(193,27,23,0.12); color:var(--accent-primary, #c11b17); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                        <i class="fas fa-times-circle" style="font-size:18px;"></i>
                    </div>
                    <div>
                        <h3 style="margin:0; font-size:16px; font-weight:700; color:var(--text-primary, #fff); line-height:1.2;">Cancel Order</h3>
                        <p id="cancelReasonSubtitle" style="margin:2px 0 0; font-size:12px; color:var(--text-secondary, #aaa);"></p>
                    </div>
                </div>
                <p style="margin:0 0 12px; font-size:13px; color:var(--text-primary, #ddd); line-height:1.4;">Please select a reason for cancelling this order. All item stocks will be restored back to inventory.</p>
                <div style="margin-bottom:18px;">
                    <label style="font-size:12px; font-weight:600; display:block; margin-bottom:6px; color:var(--text-primary, #ddd);">Reason for Cancellation</label>
                    <select id="cancelReasonSelect" style="width:100%; padding:10px 12px; background:var(--bg-primary, #121212); border:1px solid var(--border-color, #444); border-radius:8px; color:var(--text-primary, #fff); font-size:14px; font-weight:600; box-sizing:border-box; outline:none;">
                        <option value="">Select a reason...</option>
                        <option value="Invalid or fake proof of payment">Invalid or fake proof of payment</option>
                        <option value="Incorrect payment amount">Incorrect payment amount</option>
                        <option value="Payment not received">Payment not received</option>
                        <option value="Item out of stock">Item out of stock</option>
                        <option value="Customer requested cancellation">Customer requested cancellation</option>
                        <option value="Duplicate order">Duplicate order</option>
                        <option value="Unable to reach customer">Unable to reach customer</option>
                        <option value="Others">Others</option>
                    </select>
                </div>
                <div id="cancelReasonOtherWrap" style="margin-bottom:18px; display:none;">
                    <label style="font-size:12px; font-weight:600; display:block; margin-bottom:6px; color:var(--text-primary, #ddd);">Please specify reason</label>
                    <input type="text" id="cancelReasonOtherInput" placeholder="Type the reason" style="width:100%; padding:10px 12px; background:var(--bg-primary, #121212); border:1px solid var(--border-color, #444); border-radius:8px; color:var(--text-primary, #fff); font-size:14px; font-weight:600; box-sizing:border-box; outline:none;" />
                </div>
                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <button id="cancelReasonCloseBtn" type="button" class="confirm-cancel-btn" style="padding:8px 16px; border-radius:8px;">
                        <i class="fas fa-times"></i> Close
                    </button>
                    <button id="cancelReasonOkBtn" type="button" class="confirm-ok-btn" style="padding:8px 18px; border-radius:8px;" disabled>
                        <i class="fas fa-ban"></i> Confirm Cancel
                    </button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
    }

    const subtitleElem = document.getElementById('cancelReasonSubtitle');
    const selectElem = document.getElementById('cancelReasonSelect');
    const otherWrap = document.getElementById('cancelReasonOtherWrap');
    const otherInput = document.getElementById('cancelReasonOtherInput');
    const okBtn = document.getElementById('cancelReasonOkBtn');
    const closeBtn = document.getElementById('cancelReasonCloseBtn');

    if (subtitleElem) subtitleElem.textContent = 'Order #' + saleId;

    const newOkBtn = okBtn.cloneNode(true);
    okBtn.parentNode.replaceChild(newOkBtn, okBtn);
    const newCloseBtn = closeBtn.cloneNode(true);
    closeBtn.parentNode.replaceChild(newCloseBtn, closeBtn);

    selectElem.value = '';
    otherInput.value = '';
    otherWrap.style.display = 'none';

    const refreshOkState = () => {
        const reason = selectElem.value;
        const needsOther = reason === 'Others';
        otherWrap.style.display = needsOther ? 'block' : 'none';
        const valid = reason !== '' && (!needsOther || otherInput.value.trim() !== '');
        newOkBtn.disabled = !valid;
        newOkBtn.style.opacity = valid ? '' : '0.55';
        newOkBtn.style.cursor = valid ? 'pointer' : 'not-allowed';
    };
    selectElem.onchange = refreshOkState;
    otherInput.oninput = refreshOkState;
    refreshOkState();

    modal.style.display = 'flex';

    const getSelectedReason = function () {
        return selectElem.value === 'Others' ? otherInput.value.trim() : selectElem.value;
    };

    newOkBtn.addEventListener('click', function () {
        if (newOkBtn.disabled) return;
        modal.style.display = 'none';
        onConfirm(getSelectedReason());
    });
    newCloseBtn.addEventListener('click', function () {
        modal.style.display = 'none';
    });

    otherInput.onkeydown = function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            if (!newOkBtn.disabled) {
                modal.style.display = 'none';
                onConfirm(getSelectedReason());
            }
        } else if (e.key === 'Escape') {
            e.preventDefault();
            modal.style.display = 'none';
        }
    };
    selectElem.onkeydown = function (e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            modal.style.display = 'none';
        }
    };
}

window.cancelOrderWithReason = function (saleId) {
    showCancelReasonModal(saleId, function (reason) {
        const fd = new URLSearchParams();
        fd.append('sale_id', saleId);
        fd.append('status', 'CANCELLED');
        fd.append('cancel_reason', reason || '');

        fetch('update_order_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: fd.toString(),
            credentials: 'include'
        })
            .then(r => r.json())
            .then(d => {
                if (d.success) {
                    showToast('Order cancelled. Stock has been restored.', 'success');
                    setTimeout(() => window.location.href = 'POS.php?tab=orders', 800);
                } else {
                    showToast(d.error || 'Failed to cancel order.', 'error');
                }
            })
            .catch(() => showToast('Network error.', 'error'));
    });
};

window.confirmOnlineOrder = function (saleId) {
    showConfirmModal(
        'Confirm this online order and mark it as Order Placed?',
        function () {
            const fd = new URLSearchParams();
            fd.append('sale_id', saleId);
            fd.append('status', 'CONFIRMED');

            fetch('update_order_status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: fd.toString(),
                credentials: 'include'
            })
                .then(r => r.json())
                .then(d => {
                    if (d.success) {
                        showToast('Order confirmed and marked as Order Placed. ✅', 'success');
                        setTimeout(() => window.location.href = 'POS.php?tab=orders', 800);
                    } else {
                        showToast(d.error || 'Failed to confirm order.', 'error');
                    }
                })
                .catch(() => showToast('Network error.', 'error'));
        },
        {
            title: 'Confirm Online Order',
            icon: 'fa-check-circle',
            iconColor: '#16a34a',
            okLabel: 'Confirm Order',
            okIcon: 'fa-check',
            okGreen: true
        }
    );
};

// --- ORDER TRACKING UI LOGIC ---

window.switchOrderSubTab = function (tab) {
    const tabs = {
        active: { btn: document.getElementById('activeTabBtn'), section: document.getElementById('active-orders-section'), display: 'block' },
        history: { btn: document.getElementById('historyTabBtn'), section: document.getElementById('history-orders-section'), display: 'block' },
        reviews: { btn: document.getElementById('reviewsTabBtn'), section: document.getElementById('reviews-section'), display: 'block' },
        chat: { btn: document.getElementById('chatTabBtn'), section: document.getElementById('chat-section'), display: 'flex' }
    };

    Object.keys(tabs).forEach(t => {
        const item = tabs[t];
        if (!item.btn || !item.section) return;

        if (t === tab) {
            item.btn.classList.add('active');
            item.btn.style.background = 'var(--accent-primary)';
            item.btn.style.color = 'white';
            item.btn.style.border = 'none';
            item.section.style.display = item.display || 'block';
            if (t === 'chat' && typeof loadCashierConversations === 'function') {
                loadCashierConversations();
                // Size the panel to the space actually available (page chrome
                // heights vary) so the input row always fits on screen.
                if (typeof fitCashierChatPanel === 'function') {
                    requestAnimationFrame(() => fitCashierChatPanel());
                }
            }
        } else {
            item.btn.classList.remove('active');
            item.btn.style.background = 'var(--bg-card)';
            item.btn.style.color = 'var(--text-secondary)';
            item.btn.style.border = '1px solid var(--border-color)';
            item.section.style.display = 'none';
        }
    });

    // Status filter belongs to the Active Orders list only
    const statusFilterWrap = document.getElementById('orderStatusFilterWrap');
    if (statusFilterWrap) {
        statusFilterWrap.style.display = (tab === 'active') ? 'inline-flex' : 'none';
    }
};

// ── SMART ORDER ROW CLICK ──
window.handleOrderRowClick = function (event, saleId, status) {
    if (event.target.closest('.action-btn')) return;
    openOrderDetailsWithStatusSelector(saleId, status);
};

// ── ORDER DETAILS + STAGED STATUS SELECTOR MODAL ──
window.openOrderDetailsWithStatusSelector = function (saleId, currentStatus) {
    const modal = document.getElementById('orderDetailsModal');
    const content = document.getElementById('orderDetailsContent');
    const orderNum = document.getElementById('modalOrderNum');

    orderNum.innerText = 'Loading...';
    content.innerHTML = `
        <div style="text-align:center;padding:40px;">
            <i class="fas fa-spinner fa-spin" style="font-size:32px;color:var(--accent-primary);"></i>
            <p style="margin-top:15px;color:#64748b;">Loading order details...</p>
        </div>`;
    modal.style.display = 'block';

    fetch(`fetch_order_details.php?sale_id=${saleId}`, { credentials: 'include' })
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                content.innerHTML = `<p style="color:red;padding:20px;">${data.error || 'Failed to load order.'}</p>`;
                return;
            }
            const o = data.order;
            const items = data.items;
            orderNum.innerText = '#' + o.Transaction_Number;

            const hasPop = o.Reference_Number && o.Reference_Number.toLowerCase().includes('uploads/');
            const customerBlock = `
                <div style="background:var(--bg-primary);border:1px solid var(--border-color);border-radius:12px;padding:12px;margin-bottom:12px;display:flex;justify-content:space-between;align-items:flex-start;">
                    <div>
                        <div style="font-size:11px;color:var(--text-secondary);text-transform:uppercase;font-weight:700;margin-bottom:4px;">Customer</div>
                        <div style="font-weight:700;color:var(--text-primary);font-size:15px;">${(o.First_Name || '') + ' ' + (o.Last_Name || '')}</div>
                        <div style="font-size:13px;color:var(--text-secondary);margin-top:3px;"><i class="fas fa-phone" style="margin-right:6px;"></i>${o.Contact_Number || '—'}</div>
                        ${o.Delivery_Address ? `<div style="font-size:12px;color:var(--text-secondary);margin-top:3px;"><i class="fas fa-map-marker-alt" style="margin-right:6px;color:#ef4444;"></i>${o.Delivery_Address}</div>` : ''}
                    </div>
                    ${hasPop ? `
                    <div>
                        <button id="orderModalViewProofBtn" onclick="if(typeof viewProofOfPayment==='function') viewProofOfPayment('${o.Reference_Number.replace(/'/g, "\\'")}', '${o.Transaction_Number}')" 
                                style="padding:8px 14px; font-size:12px; font-weight:700; display:inline-flex; align-items:center; gap:6px; background:var(--accent-primary); color:white; border:none; border-radius:8px; cursor:pointer; width:auto; height:auto; white-space:nowrap;">
                            <i class="fas fa-receipt"></i> View Proof of Payment
                        </button>
                    </div>` : ''}
                </div>`;

            const itemsBlock = `
                <div style="margin-bottom:12px;">
                    <div style="font-size:11px;color:var(--text-secondary);text-transform:uppercase;font-weight:700;margin-bottom:8px;border-bottom:2px solid var(--accent-primary);width:fit-content;padding-bottom:4px;">Items Ordered</div>
                    ${items.map(i => `
                        <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border-color);">
                            <div>
                                <div style="font-weight:600;color:var(--text-primary);font-size:13px;">${i.Brand} ${i.Product_Name}</div>
                                <div style="font-size:11px;color:var(--text-secondary);">${i.Size || ''} ${i.Color_Name || ''}</div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-weight:700;color:var(--text-primary);">₱${parseFloat(i.Subtotal).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                                <div style="font-size:11px;color:var(--text-secondary);">${i.Quantity} × ₱${parseFloat(i.Price).toLocaleString()}</div>
                            </div>
                        </div>`).join('')}
                    <div style="display:flex;justify-content:space-between;padding:8px 0 0 0;">
                        <span style="font-weight:700;color:var(--text-primary);">Total</span>
                        <span style="font-weight:800;font-size:16px;color:var(--accent-primary);">₱${parseFloat(o.Total).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
                    </div>
                </div>`;

            // 1. Timeline configuration
            const steps = [
                'Payment Verification',
                'Preparing Order',
                'Preparing to Ship',
                'Rider Assigned',
                'Out for Delivery',
                'Delivered',
                'Completed'
            ];

            let cIndex = -1;
            if (['Payment Verification', 'Re-upload Proof of Payment', 'Payment Verified'].includes(currentStatus)) cIndex = 0;
            else if (currentStatus === 'Preparing Order') cIndex = 1;
            else if (currentStatus === 'Preparing to Ship') cIndex = 2;
            else if (['Rider Assigned', 'Shipped'].includes(currentStatus)) cIndex = 3;
            else if (['Out for Delivery', 'Delivery Concern', 'Delivery Confirmation', 'Delivery Confirmation Pending', 'Delivery Issue'].includes(currentStatus)) cIndex = 4;
            else if (currentStatus === 'Delivered') cIndex = 5;
            else if (currentStatus === 'Completed') cIndex = 6;
            else if (['Cancelled', 'CANCELLED'].includes(currentStatus)) cIndex = -99;

            let timelineHtml = `<div style="flex:1; border-right:1px solid var(--border-color); padding-right:14px;">
    <div style="font-weight:700; color:var(--text-secondary); margin-bottom:10px; font-size:12px; text-transform:uppercase; letter-spacing:0.5px;">Order Progress</div>`;

            steps.forEach((step, i) => {
                let icon, color, weight;
                if (cIndex === -99) {
                    icon = 'fa-times-circle'; color = '#ef4444'; weight = '400';
                } else if (i < cIndex || currentStatus === 'Completed') {
                    // Finished
                    icon = 'fa-check-circle'; color = '#10b981'; weight = '600';
                } else if (i === cIndex) {
                    // Current
                    icon = 'fa-circle'; color = '#3b82f6'; weight = '700';
                } else {
                    // Upcoming
                    icon = 'fa-circle'; color = '#94a3b8'; weight = '600';
                }

                const isLast = (i === steps.length - 1);
                const stepText = (i === cIndex && currentStatus === 'Re-upload Proof of Payment') ? 'Payment Verification' : step;
                const activeStateText = (i === cIndex && currentStatus === 'Re-upload Proof of Payment') ? '<div style="font-size:11px;color:#f59e0b;margin-top:2px;font-weight:600;"><i class="fas fa-exclamation-circle" style="margin-right:4px;"></i>Needs Re-upload</div>' : '';

                timelineHtml += `
                <div style="display:flex; align-items:flex-start; position:relative; min-height:36px;">
                    <div style="width:20px; display:flex; flex-direction:column; align-items:center;">
                        <i class="${(i <= cIndex && cIndex !== -99) ? 'fas' : 'far'} ${icon}" style="color:${color}; z-index:2; background:var(--bg-primary); font-size:14px; margin-top:3px;"></i>
                        ${!isLast ? `<div style="width:2px; height:100%; background:${(i < cIndex && cIndex !== -99) ? '#10b981' : '#e2e8f0'}; position:absolute; top:18px; bottom:-10px; z-index:1;"></div>` : ''}
                    </div>
                    <div style="margin-left:12px; color:${color}; font-weight:${weight}; font-size:13px; margin-top:2px;">
                        ${stepText}
                        ${activeStateText}
                    </div>
                </div>`;
            });
            timelineHtml += `</div>`;

            // 2. Actions configuration
            let actionsHtml = `<div class="stage-action-panel" style="flex:1.2; padding-left:14px;">
                <div style="font-weight:700; color:#475569; margin-bottom:10px; font-size:12px; text-transform:uppercase; letter-spacing:0.5px;">Current Stage Action</div>
                <div style="display:flex; flex-direction:column; gap:8px;">`;

            if (cIndex === -99) {
                actionsHtml += `<div style="padding:15px; background:#fef2f2; border:1px solid #fecaca; border-radius:8px; color:#b91c1c; font-weight:600; font-size:13px; text-align:center;">
                    <i class="fas fa-ban" style="margin-right:6px;"></i>Order Cancelled
                </div>`;
            } else if (currentStatus === 'Completed') {
                actionsHtml += `<div style="padding:15px; background:#ecfdf5; border:1px solid #d1fae5; border-radius:8px; color:#047857; font-weight:600; font-size:13px; text-align:center;">
                    <i class="fas fa-check-circle" style="margin-right:6px;"></i>Order Completed
                </div>`;
            } else if (['Payment Verification', 'Re-upload Proof of Payment'].includes(currentStatus)) {
                actionsHtml += `
                    <button onclick="updateOrderStatus(${saleId}, 'Payment Verified')" style="width:100%;text-align:left;background:#10b981; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                        <i class="fas fa-check-circle" style="margin-right:6px;width:18px;text-align:center;"></i> Payment Verified
                    </button>
                    ${currentStatus === 'Payment Verification' ? `
                    <button onclick="updateOrderStatus(${saleId}, 'Re-upload Proof of Payment')" style="width:100%;text-align:left;background:#f59e0b; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                        <i class="fas fa-upload" style="margin-right:6px;width:18px;text-align:center;"></i> Re-upload Proof of Payment
                    </button>` : ''}
                    <button onclick="cancelOrderWithReason(${saleId})" style="width:100%;text-align:left;background:#ef4444; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                        <i class="fas fa-times-circle" style="margin-right:6px;width:18px;text-align:center;"></i> Cancel Order
                    </button>
                `;
            } else if (currentStatus === 'Payment Verified') {
                actionsHtml += `
                    <button onclick="updateOrderStatus(${saleId}, 'Preparing to Ship')" style="width:100%; background:#3b82f6; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                         Mark as Preparing to Ship <i class="fas fa-arrow-right" style="margin-left:6px;"></i>
                    </button>
                    <button onclick="cancelOrderWithReason(${saleId})" style="width:100%;text-align:left;background:#ef4444; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                        <i class="fas fa-times-circle" style="margin-right:6px;width:18px;text-align:center;"></i> Cancel Order
                    </button>
                `;
            } else if (currentStatus === 'Preparing Order') {
                actionsHtml += `
                    <button onclick="updateOrderStatus(${saleId}, 'Preparing to Ship')" style="width:100%; background:#3b82f6; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                         Mark as Preparing to Ship <i class="fas fa-arrow-right" style="margin-left:6px;"></i>
                    </button>
                `;
            } else if (currentStatus === 'Preparing to Ship') {
                actionsHtml += `
                    <div class="inline-rider-card" style="background:#f0fdf4; border:1.5px dashed #86efac; border-radius:8px; padding:12px;">
                        <div style="font-size:12px; color:#16a34a; font-weight:700; margin-bottom:10px;"><i class="fas fa-motorcycle" style="margin-right:8px;"></i>Assign Delivery Rider</div>
                        <form id="inlineRiderForm" style="display:flex; flex-direction:column; gap:10px;">
                            <input type="hidden" name="sale_id" value="${saleId}">
                            <div>
                                <label style="font-size:11px; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Rider Name *</label>
                                <input type="text" name="rider_name" required placeholder="Full name" style="width:100%; padding:8px; border:1px solid #d1fae5; border-radius:6px; font-size:12px; box-sizing:border-box; outline:none;">
                            </div>
                            <div>
                                <label style="font-size:11px; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Contact Number *</label>
                                <input type="text" name="rider_contact" required placeholder="09XX XXX XXXX" style="width:100%; padding:8px; border:1px solid #d1fae5; border-radius:6px; font-size:12px; box-sizing:border-box; outline:none;">
                            </div>
                            <div>
                                <label style="font-size:11px; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Vehicle Info</label>
                                <input type="text" name="rider_vehicle" placeholder="Vehicle info" style="width:100%; padding:8px; border:1px solid #d1fae5; border-radius:6px; font-size:12px; box-sizing:border-box; outline:none;">
                            </div>
                            <div>
                                <label style="font-size:11px; font-weight:700; color:#475569; display:block; margin-bottom:4px;">ETA</label>
                                <input type="datetime-local" name="est_delivery_time" style="width:100%; padding:8px; border:1px solid #d1fae5; border-radius:6px; font-size:12px; box-sizing:border-box; outline:none;">
                            </div>
                            <button type="submit" style="width:100%; margin-top:5px; padding:12px; border:none; background:#16a34a; color:#fff; border-radius:6px; font-weight:700; cursor:pointer; font-size:12px;">
                                <i class="fas fa-motorcycle" style="margin-right:6px;"></i> Assign Rider
                            </button>
                        </form>
                    </div>
                `;
            } else if (['Rider Assigned', 'Shipped'].includes(currentStatus)) {
                const hasValidFee = o.Shipping_Fee !== null && parseFloat(o.Shipping_Fee) >= 0;
                actionsHtml += `
                    <div class="inline-shipping-card" style="background:#f9f5ff; border:1.5px dashed #d8b4fe; border-radius:8px; padding:15px; margin-bottom: 8px;">
                        <div style="font-size:12px; color:#7c3aed; font-weight:700; margin-bottom:12px;">
                            <i class="fas fa-truck-ramp-box" style="margin-right:8px;"></i>Out for Delivery Action
                        </div>
                        <div style="display:flex; flex-direction:column; gap:10px;">
                            <div>
                                <label style="font-size:11px; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Shipping Fee (Cash on Delivery) *</label>
                                <input type="number" id="inlineShippingFee" placeholder="e.g. 50" min="0" step="0.01" value="${o.Shipping_Fee !== null ? parseFloat(o.Shipping_Fee) : ''}" style="width:100%; padding:8px; border:1px solid #d8b4fe; border-radius:6px; font-size:12px; box-sizing:border-box; outline:none;" oninput="const btn = document.getElementById('outForDeliveryBtn'); const fee = parseFloat(this.value); btn.disabled = (this.value.trim() === '' || isNaN(fee) || fee < 0);">
                            </div>
                            <button id="outForDeliveryBtn" ${hasValidFee ? '' : 'disabled'} onclick="let fee = parseFloat(document.getElementById('inlineShippingFee').value); if(isNaN(fee) || fee < 0) { alert('Please enter a valid shipping fee.'); return; } updateOrderStatus(${saleId}, 'Out for Delivery', fee);" style="width:100%; background:#8b5cf6; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer; font-size:13px;">
                                 Out for Delivery <i class="fas fa-arrow-right" style="margin-left:6px;"></i>
                            </button>
                        </div>
                    </div>
                `;
            } else if (currentStatus === 'Out for Delivery') {
                actionsHtml += `
                    <button onclick="updateOrderStatus(${saleId}, 'Delivered')" style="width:100%; background:#10b981; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                         Mark as Delivered <i class="fas fa-arrow-right" style="margin-left:6px;"></i>
                    </button>
                `;
            } else if (currentStatus === 'Delivered') {
                actionsHtml += `
                    <button onclick="updateOrderStatus(${saleId}, 'Completed')" style="width:100%; background:#059669; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                         Complete Order <i class="fas fa-check" style="margin-left:6px;"></i>
                    </button>
                `;
            } else if (['Delivery Concern', 'Delivery Confirmation Pending', 'Delivery Issue'].includes(currentStatus)) {
                actionsHtml += `
                    <div style="padding:14px; background:#fef2f2; border:1px solid #fecaca; border-radius:8px; margin-bottom:8px;">
                        <div style="font-weight:700; color:#b91c1c; font-size:13px; margin-bottom:6px;"><i class="fas fa-exclamation-triangle" style="margin-right:6px;"></i>${currentStatus === 'Delivery Confirmation Pending' ? 'Delivery Confirmation Pending' : currentStatus === 'Delivery Issue' ? 'Delivery Issue' : 'Delivery Concern'}</div>
                        <div style="font-size:12px; color:#991b1b; line-height:1.5;">${currentStatus === 'Delivery Confirmation Pending' ? 'Customer has not yet confirmed receipt of this order. Please follow up with the customer.' : currentStatus === 'Delivery Issue' ? 'Order is flagged as a delivery issue and requires admin review.' : 'Customer reported they have NOT received this order. Please contact the customer and rider to verify.'}</div>
                    </div>
                    <button onclick="openDeliveryRetryModal(${saleId})" style="width:100%;text-align:left; background:#3b82f6; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                        <i class="fas fa-redo" style="margin-right:6px;width:18px;text-align:center;"></i>Re-attempt Delivery
                    </button>
                    <button onclick="updateOrderStatus(${saleId}, 'Delivered')" style="width:100%;text-align:left; background:#10b981; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                        <i class="fas fa-check-circle" style="margin-right:6px;width:18px;text-align:center;"></i>Confirm Delivered
                    </button>
                    <button onclick="cancelOrder(${saleId})" style="width:100%;text-align:left; background:#ef4444; color:white; border:none; padding:12px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                        <i class="fas fa-times-circle" style="margin-right:6px;width:18px;text-align:center;"></i>Cancel Order
                    </button>
                `;
            }

            actionsHtml += `</div>
                <button onclick="document.getElementById('orderDetailsModal').style.display='none'"
    style="width:100%; margin-top:12px; padding:10px; border:1px solid var(--border-color); background:var(--bg-card); color:var(--text-secondary); border-radius:10px; font-weight:600; cursor:pointer; font-size:13px;">
    Close
</button>
            </div>`;

            const wrapperHtml = `<div style="background:var(--bg-primary); border:1px solid var(--border-color); border-radius:12px; padding:14px; display:flex; margin-top:14px;">
    ${timelineHtml}
    ${actionsHtml}
</div>`;

            // Rider info block (show if rider has been assigned)
            let riderBlock = '';
            if (o.Rider_Name) {
                riderBlock = `
                <div style="background:var(--bg-primary);border:1px solid var(--border-color);border-radius:12px;padding:16px;margin-bottom:16px;">
                    <div style="font-size:11px;color:var(--text-secondary);text-transform:uppercase;font-weight:700;margin-bottom:10px;border-bottom:2px solid #8b5cf6;width:fit-content;padding-bottom:4px;">
                        <i class="fas fa-motorcycle" style="margin-right:6px;color:#8b5cf6;"></i>Delivery Rider
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div>
                            <div style="font-size:11px;color:var(--text-secondary);margin-bottom:2px;">Rider Name</div>
                            <div style="font-weight:700;color:var(--text-primary);font-size:14px;">${o.Rider_Name}</div>
                        </div>
                        <div>
                            <div style="font-size:11px;color:var(--text-secondary);margin-bottom:2px;">Contact</div>
                            <div style="font-weight:700;color:var(--text-primary);font-size:14px;">
                                <a href="tel:${o.Rider_Contact}" style="color:var(--accent-primary);text-decoration:none;">${o.Rider_Contact}</a>
                            </div>
                        </div>
                        ${o.Rider_Vehicle ? `<div>
                            <div style="font-size:11px;color:var(--text-secondary);margin-bottom:2px;">Vehicle</div>
                            <div style="font-weight:600;color:var(--text-primary);font-size:13px;">${o.Rider_Vehicle}</div>
                        </div>` : ''}
                        ${o.Est_Delivery_Time ? `<div>
                            <div style="font-size:11px;color:var(--text-secondary);margin-bottom:2px;">Est. Delivery</div>
                            <div style="font-weight:600;color:var(--text-primary);font-size:13px;">${new Date(o.Est_Delivery_Time).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })}</div>
                        </div>` : ''}
                    </div>
                </div>`;
            }

            content.innerHTML = customerBlock + itemsBlock + riderBlock + wrapperHtml;

            // Bind Rider Form Event if present
            const form = document.getElementById('inlineRiderForm');
            if (form) {
                form.addEventListener('submit', function (e) {
                    e.preventDefault();

                    const btn = form.querySelector('button[type="submit"]');
                    const riderNameInput = form.querySelector('[name="rider_name"]');
                    const riderName = riderNameInput ? riderNameInput.value.trim() : '';

                    // Custom confirmation first — Cancel/NO closes the modal
                    // with zero changes; nothing is assigned until YES.
                    showConfirmModal(
                        riderName ? `Assign rider "${riderName}" to this order?` : 'Assign this rider to the order?',
                        function () {
                            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
                            btn.disabled = true;

                            const formData = new FormData(form);

                            fetch('pos_rider_assignment.php', {
                                method: 'POST',
                                body: formData
                            })
                                .then(r => r.json())
                                .then(d => {
                                    if (d.success) {
                                        showToast('Rider assigned successfully! Order status has been updated.', 'success');
                                        setTimeout(() => window.location.reload(), 800);
                                    } else {
                                        showToast(d.error || 'Failed to assign rider.', 'error');
                                        btn.innerHTML = '<i class="fas fa-motorcycle"></i> Assign Rider';
                                        btn.disabled = false;
                                    }
                                })
                                .catch(err => {
                                    showToast('A network error occurred.', 'error');
                                    btn.innerHTML = '<i class="fas fa-motorcycle"></i> Assign Rider';
                                    btn.disabled = false;
                                });
                        },
                        {
                            title: 'Assign Delivery Rider',
                            icon: 'fa-motorcycle',
                            iconColor: '#c11b17',
                            okLabel: 'Yes, Assign Rider',
                            okIcon: 'fa-check'
                        }
                    );
                });
            }
        })
        .catch(err => {
            content.innerHTML = `<p style="color:red;padding:20px;">Error loading order: ${err.message}</p>`;
        });
};

// ── ORDER DETAILS + RIDER FORM MODAL ──
window.openOrderDetailsWithRider = function (saleId) {
    const modal = document.getElementById('orderDetailsModal');
    const content = document.getElementById('orderDetailsContent');
    const orderNum = document.getElementById('modalOrderNum');

    orderNum.innerText = 'Loading...';
    content.innerHTML = `
        <div style="text-align:center;padding:40px;">
            <i class="fas fa-spinner fa-spin" style="font-size:32px;color:var(--accent-primary);"></i>
            <p style="margin-top:15px;color:#64748b;">Loading order details...</p>
        </div>`;
    modal.style.display = 'block';

    fetch(`fetch_order_details.php?sale_id=${saleId}`, { credentials: 'include' })
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                content.innerHTML = `<p style="color:red;padding:20px;">${data.error || 'Failed to load order.'}</p>`;
                return;
            }
            const o = data.order;
            const items = data.items;
            orderNum.innerText = '#' + o.Transaction_Number;

            const customerBlock = `
                <div style="background:#f8fafc;border-radius:12px;padding:16px;margin-bottom:16px;display:flex;justify-content:space-between;align-items:flex-start;">
                    <div>
                        <div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;margin-bottom:4px;">Customer</div>
                        <div style="font-weight:700;color:#1e293b;font-size:16px;">${(o.First_Name || '') + ' ' + (o.Last_Name || '')}</div>
                        <div style="font-size:13px;color:#64748b;margin-top:3px;"><i class="fas fa-phone" style="margin-right:6px;"></i>${o.Contact_Number || '—'}</div>
                        ${o.Delivery_Address ? `<div style="font-size:12px;color:#94a3b8;margin-top:3px;"><i class="fas fa-map-marker-alt" style="margin-right:6px;"></i>${o.Delivery_Address}</div>` : ''}
                    </div>
                    <div class="status-badge ${o.Status.toLowerCase()}" style="font-size:11px;">
                        <i class="fas fa-circle" style="font-size:7px;"></i> ${o.Status.replace(/_/g, ' ')}
                    </div>
                </div>`;

            const itemsBlock = `
                <div style="margin-bottom:16px;">
                    <div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;margin-bottom:10px;border-bottom:2px solid var(--accent-primary);width:fit-content;padding-bottom:4px;">Items Ordered</div>
                    ${items.map(i => `
                        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;">
                            <div>
                                <div style="font-weight:600;color:#1e293b;font-size:13px;">${i.Brand} ${i.Product_Name}</div>
                                <div style="font-size:11px;color:#94a3b8;">${i.Size || ''} ${i.Color_Name || ''}</div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-weight:700;color:#1e293b;">₱${parseFloat(i.Subtotal).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                                <div style="font-size:11px;color:#94a3b8;">${i.Quantity} × ₱${parseFloat(i.Price).toLocaleString()}</div>
                            </div>
                        </div>`).join('')}
                    <div style="display:flex;justify-content:space-between;padding:12px 0 0 0;">
                        <span style="font-weight:700;color:#1e293b;">Total</span>
                        <span style="font-weight:800;font-size:18px;color:var(--accent-primary);">₱${parseFloat(o.Total).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
                    </div>
                </div>`;

            // If rider already assigned, show rider info instead of form
            const riderBlock = o.Rider_Name ? `
                <div style="background:#fff7ed;border:1px solid #ffedd5;border-radius:12px;padding:16px;">
                    <div style="font-size:12px;color:#ea580c;font-weight:700;margin-bottom:10px;"><i class="fas fa-motorcycle" style="margin-right:8px;"></i>Rider Assigned</div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:13px;">
                        <div><span style="color:#64748b;">Name:</span> <strong>${o.Rider_Name}</strong></div>
                        <div><span style="color:#64748b;">Contact:</span> <strong>${o.Rider_Contact || '—'}</strong></div>
                        <div><span style="color:#64748b;">Vehicle:</span> <strong>${o.Rider_Vehicle || '—'}</strong></div>
                        <div><span style="color:#64748b;">ETA:</span> <strong>${o.Est_Delivery_Time || '—'}</strong></div>
                    </div>
                    ${o.Delivery_Notes ? `<div style="margin-top:8px;font-size:12px;font-style:italic;color:#9a3412;">${o.Delivery_Notes}</div>` : ''}
                </div>` : `
                <div class="inline-rider-card" style="background:#f0fdf4;border:1.5px dashed #86efac;border-radius:12px;padding:14px;">
                    <div style="font-size:12px;color:#16a34a;font-weight:700;margin-bottom:10px;"><i class="fas fa-motorcycle" style="margin-right:8px;"></i>Assign Delivery Rider</div>
                    <form id="inlineRiderForm" style="display:flex;flex-direction:column;gap:12px;">
                        <input type="hidden" name="sale_id" value="${saleId}">
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                            <div>
                                <label style="font-size:11px;font-weight:700;color:#475569;display:block;margin-bottom:5px;">Rider Name *</label>
                                <input type="text" name="rider_name" required placeholder="Full name"
                                    style="width:100%;padding:10px;border:1.5px solid #d1fae5;border-radius:8px;font-size:13px;background:#fff;box-sizing:border-box;">
                            </div>
                            <div>
                                <label style="font-size:11px;font-weight:700;color:#475569;display:block;margin-bottom:5px;">Contact Number *</label>
                                <input type="text" name="rider_contact" required placeholder="09XX XXX XXXX"
                                    style="width:100%;padding:10px;border:1.5px solid #d1fae5;border-radius:8px;font-size:13px;background:#fff;box-sizing:border-box;">
                            </div>
                            <div>
                                <label style="font-size:11px;font-weight:700;color:#475569;display:block;margin-bottom:5px;">Vehicle Info</label>
                                <input type="text" name="rider_vehicle" placeholder="e.g. Honda Click ABC-123"
                                    style="width:100%;padding:10px;border:1.5px solid #d1fae5;border-radius:8px;font-size:13px;background:#fff;box-sizing:border-box;">
                            </div>
                            <div>
                                <label style="font-size:11px;font-weight:700;color:#475569;display:block;margin-bottom:5px;">Est. Delivery Time</label>
                                <input type="datetime-local" name="est_delivery_time"
                                    style="width:100%;padding:10px;border:1.5px solid #d1fae5;border-radius:8px;font-size:13px;background:#fff;box-sizing:border-box;">
                            </div>
                        </div>
                        <div>
                            <label style="font-size:11px;font-weight:700;color:#475569;display:block;margin-bottom:5px;">Delivery Notes</label>
                            <textarea name="delivery_notes" rows="2" placeholder="Special instructions..."
                                style="width:100%;padding:10px;border:1.5px solid #d1fae5;border-radius:8px;font-size:13px;background:#fff;resize:none;box-sizing:border-box;"></textarea>
                        </div>
                        <div style="display:flex;gap:10px;margin-top:4px;">
                            <button type="button" onclick="document.getElementById('orderDetailsModal').style.display='none'"
                                style="flex:1;padding:12px;border:1px solid #e2e8f0;background:#fff;color:#64748b;border-radius:10px;font-weight:600;cursor:pointer;font-size:13px;">
                                Cancel
                            </button>
                            <button type="submit"
                                style="flex:2;padding:12px;border:none;background:#16a34a;color:#fff;border-radius:10px;font-weight:700;cursor:pointer;font-size:13px;">
                                <i class="fas fa-motorcycle" style="margin-right:6px;"></i>Assign Rider & Set Ready for Pickup
                            </button>
                        </div>
                    </form>
                </div>`;

            content.innerHTML = customerBlock + itemsBlock + riderBlock;

            // Attach form submit
            const form = document.getElementById('inlineRiderForm');
            if (form) {
                form.addEventListener('submit', function (e) {
                    e.preventDefault();
                    const fd = new FormData(form);
                    const btn = form.querySelector('button[type="submit"]');
                    btn.disabled = true;
                    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Assigning...';

                    fetch('pos_rider_assignment.php', { method: 'POST', body: fd, credentials: 'include' })
                        .then(r => r.json())
                        .then(d => {
                            if (d.success) {
                                showToast('Rider assigned! Status → Ready for Pickup 🎉', 'success');
                                document.getElementById('orderDetailsModal').style.display = 'none';
                                setTimeout(() => window.location.href = 'POS.php?tab=orders', 800);
                            }
                            else {
                                showToast(d.error || 'Failed to assign rider.', 'error');
                                btn.disabled = false;
                                btn.innerHTML = '<i class="fas fa-motorcycle" style="margin-right:6px;"></i>Assign Rider & Set Ready for Pickup';
                            }
                        })
                        .catch(() => {
                            showToast('Network error. Please try again.', 'error');
                            btn.disabled = false;
                        });
                });
            }
        })
        .catch(() => {
            content.innerHTML = `<p style="color:red;padding:20px;">Network error. Please try again.</p>`;
        });
};

window.openOrderDetailsWithProgress = function (saleId, opts) {
    const modal = document.getElementById('orderDetailsModal');
    const content = document.getElementById('orderDetailsContent');
    const orderNum = document.getElementById('modalOrderNum');

    orderNum.innerText = 'Loading...';
    content.innerHTML = `
        <div style="text-align:center;padding:40px;">
            <i class="fas fa-spinner fa-spin" style="font-size:32px;color:var(--accent-primary);"></i>
            <p style="margin-top:15px;color:#64748b;">Loading order details...</p>
        </div>`;
    modal.style.display = 'block';

    fetch(`fetch_order_details.php?sale_id=${saleId}`, { credentials: 'include' })
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                content.innerHTML = `<p style="color:red;padding:20px;">${data.error || 'Failed to load.'}</p>`;
                return;
            }
            const o = data.order;
            const items = data.items;
            orderNum.innerText = '#' + o.Transaction_Number;

            const customerBlock = `
                <div style="background:var(--bg-primary);border-radius:12px;padding:16px;margin-bottom:16px;display:flex;justify-content:space-between;align-items:flex-start;">
                    <div>
                        <div style="font-size:11px;color:var(--text-secondary);text-transform:uppercase;font-weight:700;margin-bottom:4px;">Customer</div>
                        <div style="font-weight:700;color:var(--text-primary);font-size:16px;">${(o.First_Name || '') + ' ' + (o.Last_Name || '')}</div>
                        <div style="font-size:13px;color:var(--text-secondary);margin-top:3px;"><i class="fas fa-phone" style="margin-right:6px;"></i>${o.Contact_Number || '—'}</div>
                        ${o.Delivery_Address ? `<div style="font-size:12px;color:var(--text-secondary);margin-top:3px;"><i class="fas fa-map-marker-alt" style="margin-right:6px;color:#ef4444;"></i>${o.Delivery_Address}</div>` : ''}
                    </div>
                    <span class="status-badge ${o.Status.toLowerCase()}" style="font-size:11px;">
                        <i class="fas fa-circle" style="font-size:7px;"></i> ${o.Status.replace(/_/g, ' ')}
                    </span>
                </div>`;

            const itemsBlock = `
                <div style="margin-bottom:12px;">
                    <div style="font-size:11px;color:var(--text-secondary);text-transform:uppercase;font-weight:700;margin-bottom:8px;border-bottom:2px solid var(--accent-primary);width:fit-content;padding-bottom:4px;">Items Ordered</div>
                    ${items.map(i => `
                        <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border-color);">
                            <div>
                                <div style="font-weight:600;color:var(--text-primary);font-size:13px;">${i.Brand} ${i.Product_Name}</div>
                                <div style="font-size:11px;color:var(--text-secondary);">${i.Size || ''} ${i.Color_Name || ''}</div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-weight:700;color:var(--text-primary);">₱${parseFloat(i.Subtotal).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                                <div style="font-size:11px;color:var(--text-secondary);">${i.Quantity} × ₱${parseFloat(i.Price).toLocaleString()}</div>
                            </div>
                        </div>`).join('')}
                    <div style="display:flex;justify-content:space-between;padding:8px 0 0 0;">
                        <span style="font-weight:700;color:var(--text-primary);">Total</span>
                        <span style="font-weight:800;font-size:16px;color:var(--accent-primary);">₱${parseFloat(o.Total).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
                    </div>
                </div>`;

            // Rider info block
            const riderBlock = o.Rider_Name ? `
                <div style="background:rgba(234,88,12,0.06);border:1px solid rgba(234,88,12,0.2);border-radius:12px;padding:16px;margin-bottom:16px;">
                    <div style="font-size:12px;color:#ea580c;font-weight:700;margin-bottom:10px;">
                        <i class="fas fa-motorcycle" style="margin-right:8px;"></i>Rider Details
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:13px;color:var(--text-primary);">
                        <div><span style="color:var(--text-secondary);">Name: </span><strong>${o.Rider_Name}</strong></div>
                        <div><span style="color:var(--text-secondary);">Contact: </span><strong>${o.Rider_Contact || '—'}</strong></div>
                        <div><span style="color:var(--text-secondary);">Vehicle: </span><strong>${o.Rider_Vehicle || '—'}</strong></div>
                        <div><span style="color:var(--text-secondary);">ETA: </span><strong>${o.Est_Delivery_Time || '—'}</strong></div>
                    </div>
                </div>` : '';

            // Progress action block
            const progressBlock = `
                <div style="background:var(--bg-primary);border:1.5px solid var(--border-color);border-radius:12px;padding:20px;text-align:center;">
                    <div style="font-size:48px;margin-bottom:12px;">${opts.emoji}</div>
                    <h4 style="margin:0 0 8px 0;color:var(--text-primary);font-size:17px;">${opts.title}</h4>
                    <p style="margin:0 0 20px 0;color:var(--text-secondary);font-size:13px;line-height:1.6;">${opts.message}</p>
                    <div style="display:flex;gap:12px;">
                        <button onclick="document.getElementById('orderDetailsModal').style.display='none'"
                            style="flex:1;padding:12px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-secondary);border-radius:10px;font-weight:600;cursor:pointer;font-size:13px;">
                            ${opts.cancelLabel}
                        </button>
                        <button id="progressConfirmBtn"
                            style="flex:2;padding:12px;border:none;background:var(--accent-primary);color:#fff;border-radius:10px;font-weight:700;cursor:pointer;font-size:14px;">
                            ${opts.confirmLabel}
                        </button>
                    </div>
                </div>`;

            content.innerHTML = customerBlock + itemsBlock + riderBlock + progressBlock;

            // Attach confirm button
            document.getElementById('progressConfirmBtn').addEventListener('click', function () {
                this.disabled = true;
                this.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating...';

                const fd = new URLSearchParams();
                fd.append('sale_id', saleId);
                fd.append('status', opts.nextStatus);

                fetch('update_order_status.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: fd.toString(),
                    credentials: 'include'
                })
                    .then(r => r.json())
                    .then(d => {
                        if (d.success) {
                            showToast(`Order updated → ${opts.nextStatus.replace(/_/g, ' ')} ✅`, 'success');
                            document.getElementById('orderDetailsModal').style.display = 'none';
                            setTimeout(() => window.location.href = 'POS.php?tab=orders', 800);
                        } else {
                            showToast(d.error || 'Failed to update.', 'error');
                        }
                    })
                    .catch(() => showToast('Network error.', 'error'));
            });
        })
        .catch(() => {
            content.innerHTML = `<p style="color:red;padding:20px;">Network error. Please try again.</p>`;
        });
};

// Handle Rider Assignment Form

// Search Logic for Orders
document.addEventListener('input', function (e) {
    if (e.target && e.target.id === 'orderSearchBox') {
        const query = e.target.value.toLowerCase();
        const activeRows = document.querySelectorAll('#activeOrdersTable tbody tr');
        const historyRows = document.querySelectorAll('#historyOrdersTable tbody tr');

        [...activeRows, ...historyRows].forEach(row => {
            if (row.cells.length < 2) return; // Skip "No orders" row
            const text = row.innerText.toLowerCase();
            row.style.display = text.includes(query) ? '' : 'none';
        });
    }
});




// ============================================
// BARCODE SCANNER LISTENER (POS SPECIFIC)
// ============================================
let barcodeBuffer = '';
let barcodeTimer = null;

const BARCODE_MIN_LENGTH = 6;

document.addEventListener('keydown', function (e) {
    if (!document.getElementById('cartContainer')) return;

    if (e.key === 'Enter') {
        const scannedValue = barcodeBuffer.trim();
        if (scannedValue.length >= BARCODE_MIN_LENGTH) {
            handleBarcodeScanned(scannedValue);
        }
        barcodeBuffer = '';
        clearTimeout(barcodeTimer);
        return;
    }

    if (e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey) {
        barcodeBuffer += e.key;
        clearTimeout(barcodeTimer);
        barcodeTimer = setTimeout(() => {
            barcodeBuffer = '';
        }, 80);
    }
});

function handleBarcodeScanned(barcode) {
    if (typeof showToast === 'undefined' && typeof alert !== 'undefined') {
        window.showToast = function (msg) { alert(msg); };
    }

    const searchInputs = document.querySelectorAll('#searchBox, #productSearchInput, .search-box-v2');
    searchInputs.forEach(input => {
        if (input) input.value = '';
    });

    fetch('fetch_product_by_barcode.php?barcode=' + encodeURIComponent(barcode))
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const product = data.product;
                const existingIndex = cart.findIndex(i => i.variant_id == product.Variant_ID && !i.is_freebie);
                const isShoes = (product.Category_Name !== 'Sock-Freebies');
                const variantLabel = [product.Size, product.Size_Unit, product.Color_Name].filter(Boolean).join(' / ');
                const productLabel = `${product.Brand} ${product.Product_Name}${variantLabel ? ' (' + variantLabel + ')' : ''}`;

                if (existingIndex > -1) {
                    if (cart[existingIndex].quantity < product.Stock) {
                        cart[existingIndex].quantity++;
                        updateCart();
                        if (typeof showSuccessAlert === 'function') showSuccessAlert(`Updated quantity for ${productLabel}`);
                    } else {
                        if (typeof showToast === 'function') showToast('Not enough stock available', 'error');
                    }
                } else {
                    cart.push({
                        variant_id: product.Variant_ID,
                        brand: product.Brand,
                        name: product.Product_Name,
                        variant_display: variantLabel,
                        price: parseFloat(product.Price),
                        quantity: 1,
                        max_stock: parseInt(product.Stock),
                        is_freebie: false,
                        is_shoes: isShoes
                    });

                    if (isShoes && typeof freebieVariants !== 'undefined' && freebieVariants.length > 0) {
                        const freebie = freebieVariants[0];
                        const freebieIndex = cart.findIndex(i => i.is_freebie && i.variant_id == freebie.Variant_ID);
                        if (freebieIndex > -1) {
                            if (cart[freebieIndex].quantity < freebie.Stock) {
                                cart[freebieIndex].quantity++;
                            }
                        } else if (freebie.Stock > 0) {
                            cart.push({
                                variant_id: freebie.Variant_ID,
                                brand: freebie.Brand,
                                name: freebie.Product_Name,
                                variant_display: freebie.Size + (freebie.Size_Unit ? ' ' + freebie.Size_Unit : '') + ' / ' + freebie.Color_Name,
                                price: 0,
                                quantity: 1,
                                max_stock: parseInt(freebie.Stock),
                                is_freebie: true
                            });
                        }
                    }
                    updateCart();
                    if (typeof showSuccessAlert === 'function') showSuccessAlert(`Added ${productLabel} to cart`);
                }
            } else {
                if (typeof showToast === 'function') showToast(data.error || 'Barcode not found. Please try again.', 'error');
            }
        })
        .catch(err => {
            console.error('Barcode Fetch Error:', err);
            if (typeof showToast === 'function') showToast('System error searching barcode', 'error');
        });
}

/* ==========================================================================
   UNIVERSAL TAB PERSISTENCE SYSTEM ACROSS ALL MODULES
   ========================================================================== */
function initUniversalTabPersistence() {
    try {
        const pagePath = window.location.pathname.replace(/\/$/, '');
        const urlParams = new URLSearchParams(window.location.search);

        // 1. Check POS Main Tabs (`.pos-main-tabs`)
        const posMainContainer = document.querySelector('.pos-main-tabs');
        if (posMainContainer) {
            const groupKey = 'activeTab_' + pagePath + '_pos_main';
            const savedTarget = localStorage.getItem(groupKey);

            if (!urlParams.has('tab') && savedTarget) {
                const targetBtn = posMainContainer.querySelector(`[data-target="${savedTarget}"]`);
                if (targetBtn && !targetBtn.classList.contains('active')) {
                    document.querySelectorAll('.pos-main-tab').forEach(t => t.classList.remove('active'));
                    targetBtn.classList.add('active');

                    document.querySelectorAll('.pos-tab-content-area').forEach(c => c.style.display = 'none');
                    const targetContent = document.getElementById(savedTarget);
                    if (targetContent) {
                        targetContent.style.display = 'block';
                    }
                }
            }

            posMainContainer.addEventListener('click', function (e) {
                const btn = e.target.closest('.pos-main-tab');
                if (btn) {
                    const target = btn.getAttribute('data-target');
                    if (target) {
                        localStorage.setItem(groupKey, target);
                    }
                }
            });
        }

        // 2. Check POS Category Tabs (`.category-tabs-v2`)
        const catTabsContainer = document.querySelector('.category-tabs-v2');
        if (catTabsContainer) {
            const groupKey = 'activeTab_' + pagePath + '_pos_cat';
            const savedCat = localStorage.getItem(groupKey);

            if (!urlParams.has('category') && savedCat) {
                const targetCatBtn = catTabsContainer.querySelector(`[data-category="${savedCat}"]`);
                if (targetCatBtn) {
                    document.querySelectorAll('.cat-tab').forEach(b => b.classList.remove('active'));
                    targetCatBtn.classList.add('active');
                    if (typeof window.updateProductGridDisplay === 'function') {
                        window.updateProductGridDisplay();
                    }
                }
            }

            catTabsContainer.addEventListener('click', function (e) {
                const btn = e.target.closest('.cat-tab');
                if (btn) {
                    const cat = btn.getAttribute('data-category');
                    if (cat !== null && cat !== undefined) {
                        localStorage.setItem(groupKey, cat);
                    }
                }
            });
        }

        // 3. Generic listener for tab containers with data-target or data-status or data-tab
        document.querySelectorAll('.status-tabs, .filter-tabs, .nav-tabs, .tab-group').forEach((container, idx) => {
            const groupKey = 'activeTab_' + pagePath + '_group_' + idx;
            const savedVal = localStorage.getItem(groupKey);

            if (savedVal) {
                const matchingBtn = container.querySelector(`[data-target="${savedVal}"], [data-status="${savedVal}"], [data-tab="${savedVal}"]`);
                if (matchingBtn && !matchingBtn.classList.contains('active')) {
                    matchingBtn.click();
                }
            }

            container.addEventListener('click', function (e) {
                const btn = e.target.closest('button, a, .tab, .filter-tab, .status-tab');
                if (btn) {
                    const val = btn.getAttribute('data-target') || btn.getAttribute('data-status') || btn.getAttribute('data-tab');
                    if (val) {
                        localStorage.setItem(groupKey, val);
                    }
                }
            });
        });

    } catch (err) {
        console.warn('Tab persistence error:', err);
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initUniversalTabPersistence);
} else {
    initUniversalTabPersistence();
}

// ═══════════════════════════════════════════════════════════════════
// CASHIER CHAT (staff side of the existing customer chat system).
// Drives the chat panel in POS.php via chat_staff_api.php. Loaded only
// where the panel exists; every entry point guards missing elements.
// ═══════════════════════════════════════════════════════════════════
(function () {
    function hasChatPanel() {
        return !!document.getElementById('chat-section');
    }

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatChatTime(ts) {
        if (!ts) return '';
        const d = new Date(String(ts).replace(' ', 'T'));
        if (isNaN(d.getTime())) return String(ts);
        return d.toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function cashierChatCsrf() {
        const m = document.cookie.match(/(?:^|;\s*)app_csrf=([a-f0-9]{64})/);
        return m ? m[1] : '';
    }

    const CashierChat = {
        customerId: 0,
        orderId: null,
        saleId: 0,
        customerName: '',
        orderLabel: '',
        pollTimer: null,
        lastMsgId: 0,
        replyTo: null,
        sending: false,
        typingAt: 0
    };
    window.CashierChat = CashierChat;

    function isChatTabVisible() {
        const sec = document.getElementById('chat-section');
        return !!sec && sec.style.display !== 'none';
    }

    // Size the section to exactly fill the space available: the binding edge
    // is the tab box bottom (it clips via overflow:hidden), the wrapper box
    // bottom when it scrolls, or the viewport bottom — whichever is smallest.
    // This both removes empty space below and guarantees the composer fits.
    function fitCashierChatPanel() {
        const sec = document.getElementById('chat-section');
        if (!sec || sec.style.display === 'none') return;
        const secRect = sec.getBoundingClientRect();
        if (secRect.top < 0 || secRect.top >= window.innerHeight) return;
        const tab = document.getElementById('pos-manage-orders-tab');
        const wrap = sec.parentElement;
        let edge = window.innerHeight;
        [tab, wrap].forEach(box => {
            if (!box || box === sec) return;
            const cs = window.getComputedStyle ? getComputedStyle(box) : null;
            const oy = cs ? cs.overflowY : '';
            if (oy !== 'hidden' && oy !== 'auto' && oy !== 'scroll') return;
            const bottom = box.getBoundingClientRect().bottom;
            if (bottom < edge) edge = bottom;
        });
        const target = Math.floor(edge - secRect.top - 8);
        if (target <= 0) return;
        const cur = Math.floor(secRect.height);
        if (Math.abs(target - cur) > 2) {
            sec.style.height = Math.max(300, target) + 'px';
        }
    }
    window.fitCashierChatPanel = fitCashierChatPanel;

    function stopChatPolling() {
        if (CashierChat.pollTimer) {
            clearInterval(CashierChat.pollTimer);
            CashierChat.pollTimer = null;
        }
    }

    // Open the staff chat for a customer in the context of an order.
    // Called by the "Chat with Customer" buttons in Active Orders.
    // Find-or-create: resolve_thread returns the EXISTING thread when the
    // customer already has one, so opening never duplicates conversations
    // (opening itself inserts nothing — safe under rapid/double clicks).
    window._openCashierChatFromOrder = function (customerId, saleId) {
        if (!hasChatPanel()) return;
        customerId = parseInt(customerId, 10) || 0;
        saleId = parseInt(saleId, 10) || 0;
        if (typeof window.switchOrderSubTab === 'function') {
            window.switchOrderSubTab('chat');
        } else {
            const sec = document.getElementById('chat-section');
            if (sec) sec.style.display = 'flex';
        }
        if (customerId <= 0 && !(saleId > 0)) {
            if (typeof showToast === 'function') showToast('Could not identify the customer for this order.', 'error');
            return;
        }
        fetch('chat_staff_api.php?action=resolve_thread&customer_id=' + customerId + '&sale_id=' + saleId, { credentials: 'include' })
            .then(res => res.json())
            .then(data => {
                if (data && data.success && parseInt(data.customer_id, 10) > 0) {
                    const label = (data.order_id != null)
                        ? 'Order #' + data.order_id
                        : (data.transaction_number ? 'Order #' + data.transaction_number : 'General chat');
                    openCashierConversation(parseInt(data.customer_id, 10), {
                        orderId: (data.order_id != null) ? data.order_id : null,
                        saleId: saleId,
                        customerName: data.customer_name || undefined,
                        orderLabel: label
                    });
                } else if (typeof showToast === 'function') {
                    showToast(data && data.error ? data.error : 'Could not identify the customer for this order.', 'error');
                }
            })
            .catch(() => {
                if (typeof showToast === 'function') showToast('Network error opening chat.', 'error');
            });
    };

    function setChatHeader() {
        const nameEl = document.getElementById('chatAreaCustomerName');
        const orderEl = document.getElementById('chatAreaOrderInfo');
        const headEl = document.getElementById('chatAreaHeader');
        const inputEl = document.getElementById('chatAreaInput');
        if (nameEl) nameEl.textContent = CashierChat.customerName || 'Customer';
        if (orderEl) {
            if (CashierChat.orderLabel) {
                orderEl.textContent = CashierChat.orderLabel;
                orderEl.style.display = 'block';
            } else {
                orderEl.style.display = 'none';
            }
        }
        if (headEl) headEl.style.display = 'flex';
        if (inputEl) inputEl.style.display = 'block';
        const cid = document.getElementById('cashierChatCustomerId');
        const oid = document.getElementById('cashierChatOrderId');
        if (cid) cid.value = CashierChat.customerId || '';
        if (oid) oid.value = CashierChat.orderId || '';
    }

    // Move the conversation-list highlight to the given customer instantly,
    // without waiting for a list reload.
    function moveCashierHighlight(customerId) {
        const list = document.getElementById('chatConvItems');
        if (!list) return;
        list.querySelectorAll('[data-cid]').forEach(row => {
            const on = parseInt(row.getAttribute('data-cid'), 10) === customerId;
            row.style.background = on ? 'rgba(193,27,23,0.08)' : '';
            row.style.borderColor = on ? '#c11b17' : '';
        });
    }

    function openCashierConversation(customerId, opts) {
        opts = opts || {};
        customerId = parseInt(customerId, 10) || 0;
        if (customerId <= 0) return;
        CashierChat.customerId = customerId;
        CashierChat.orderId = opts.orderId != null ? opts.orderId : null;
        CashierChat.saleId = parseInt(opts.saleId, 10) || 0;
        // Never carry over the previous conversation's name — it belongs to a
        // different customer until proven otherwise below.
        CashierChat.customerName = opts.customerName || 'Customer';
        CashierChat.orderLabel = opts.orderLabel || '';
        CashierChat.lastMsgId = 0;
        CashierChat.replyTo = null;
        // New generation: any in-flight fetch from the previous conversation
        // must not render into this one.
        CashierChat.gen = (CashierChat.gen || 0) + 1;
        if (typeof cancelChatReply === 'function') cancelChatReply(true);
        clearCashierChatAttachment();
        const messageBox = document.getElementById('chatAreaMessages');
        if (messageBox) messageBox.innerHTML = '';
        setChatHeader();
        // Move the list highlight immediately to the clicked customer.
        moveCashierHighlight(customerId);
        // Resolve the display name from the conversation list when unknown.
        // When opened without any order context (e.g. from customer search),
        // adopt the customer's most recent thread so their actual order
        // conversation loads instead of only the general thread.
        fetch('chat_staff_api.php?action=conversations', { credentials: 'include' })
            .then(res => res.json())
            .then(data => {
                if (CashierChat.customerId !== customerId) return; // switched meanwhile
                if (data && data.success && Array.isArray(data.conversations)) {
                    const found = data.conversations.find(c => parseInt(c.customer_id, 10) === customerId);
                    if (found) {
                        if (!opts.customerName && found.customer_name) {
                            CashierChat.customerName = found.customer_name;
                        }
                        if (!CashierChat.orderId && !CashierChat.saleId && found.conversations && found.conversations.length && found.conversations[0].order_id) {
                            CashierChat.orderId = found.conversations[0].order_id;
                            CashierChat.orderLabel = 'Order #' + found.conversations[0].order_id;
                        }
                        setChatHeader();
                    }
                }
                fetchCashierMessages(false);
            })
            .catch(() => { if (CashierChat.customerId === customerId) fetchCashierMessages(false); });
        if (CashierChat.orderId) fetchCashierMessages(false);
        stopChatPolling();
        CashierChat.pollTimer = setInterval(() => {
            if (isChatTabVisible() && CashierChat.customerId > 0) fetchCashierMessages(true, true);
        }, 1500);
        markCashierRead();
    }
    window.openCashierConversation = openCashierConversation;

    function buildFetchUrl(allThreads) {
        let url = 'chat_staff_api.php?action=fetch&customer_id=' + CashierChat.customerId;
        if (CashierChat.orderId) url += '&order_id=' + CashierChat.orderId;
        if (CashierChat.lastMsgId > 0) url += '&after=' + CashierChat.lastMsgId;
        if (allThreads) url += '&all_threads=1';
        return url;
    }

    function fetchCashierMessages(silent, allThreads) {
        if (!hasChatPanel() || CashierChat.customerId <= 0) return;
        const myGen = CashierChat.gen || 0;
        const myCustomer = CashierChat.customerId;
        const myOrder = CashierChat.orderId;
        fetch(buildFetchUrl(allThreads), { credentials: 'include' })
            .then(res => res.json())
            .then(data => {
                // Drop stale responses: another conversation was opened after
                // this request started.
                if ((CashierChat.gen || 0) !== myGen) return;
                if (CashierChat.customerId !== myCustomer || CashierChat.orderId !== myOrder) return;
                if (!data || !data.success || !Array.isArray(data.messages)) return;
                renderCashierMessages(data.messages);
                markCashierRead();
            })
            .catch(() => {
                if (!silent && typeof showToast === 'function') showToast('Could not load messages.', 'error');
            });
    }

    function renderCashierMessages(messages) {
        const box = document.getElementById('chatAreaMessages');
        if (!box) return;
        const nearBottom = (box.scrollHeight - box.scrollTop - box.clientHeight) < 120;
        const firstLoad = CashierChat.lastMsgId === 0;
        if (!messages.length) {
            if (firstLoad) {
                box.innerHTML = '<div style="text-align:center;padding:40px 16px;color:var(--text-secondary);">'
                    + '<i class="fas fa-comment-dots" style="font-size:2rem;opacity:0.15;margin-bottom:10px;display:block;"></i>'
                    + '<p style="margin:0;font-size:12px;">No messages yet. Say hello to the customer!</p></div>';
            }
            return;
        }
        const existingIds = new Set(Array.from(box.querySelectorAll('[data-msgid]')).map(el => el.getAttribute('data-msgid')));
        if (firstLoad) box.innerHTML = '';
        let html = '';
        messages.forEach(m => {
            const id = parseInt(m.Message_ID, 10) || 0;
            if (existingIds.has(String(id))) return;
            if (id > CashierChat.lastMsgId) CashierChat.lastMsgId = id;
            const mine = (m.Sender_Type === 'CASHIER');
            const sys = (m.Sender_Type === 'SYSTEM');
            const bubble = mine
                ? 'background:#c11b17;color:#fff;border-radius:10px 10px 2px 10px;'
                : 'background:var(--bg-primary);color:var(--text-primary);border:1px solid var(--border-color);border-radius:10px 10px 10px 2px;';
            const align = sys ? 'center' : (mine ? 'flex-end' : 'flex-start');
            let inner = '';
            if (m.Reply_Message) {
                inner += '<div style="font-size:10px;opacity:0.75;border-left:2px solid currentColor;padding-left:6px;margin-bottom:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:220px;">' + esc(m.Reply_Message) + '</div>';
            }
            if (m.Message) {
                inner += '<div style="white-space:pre-wrap;word-break:break-word;">' + esc(m.Message) + '</div>';
            }
            if (m.Attachment_Path) {
                // Serve via the authorized proxy (works on any deploy path),
                // mirroring the customer-side rendering.
                const aType = (m.Attachment_Type === 'video') ? 'video' : 'image';
                const aName = esc(m.Attachment_Name || (aType === 'video' ? 'Video' : 'Image'));
                const aUrl = 'chat_attachment.php?id=' + encodeURIComponent(id);
                const aUrlJs = aUrl.replace(/'/g, "\\'");
                if (aType === 'image') {
                    inner += '<button type="button" onclick="event.stopPropagation();if(typeof openChatMediaViewer===\'function\')openChatMediaViewer(\'' + aUrlJs + '\',\'image\')" aria-label="View attached image" '
                        + 'style="padding:0;border:0;background:transparent;cursor:zoom-in;display:block;margin-top:6px;">'
                        + '<img src="' + aUrl + '" alt="' + aName + '" loading="lazy" '
                        + 'style="max-width:200px;max-height:150px;border-radius:6px;display:block;"></button>';
                } else {
                    inner += '<div style="position:relative;margin-top:6px;max-width:220px;">'
                        + '<video src="' + aUrl + '" controls playsinline preload="metadata" '
                        + 'style="width:100%;max-height:160px;border-radius:6px;background:#000;display:block;"></video>'
                        + '<button type="button" onclick="event.stopPropagation();if(typeof openChatMediaViewer===\'function\')openChatMediaViewer(\'' + aUrlJs + '\',\'video\')" aria-label="Expand video" title="Expand video" '
                        + 'style="position:absolute;top:6px;right:6px;width:28px;height:28px;border:0;border-radius:6px;background:rgba(0,0,0,.65);color:#fff;cursor:pointer;">'
                        + '<i class="fas fa-expand"></i></button></div>';
                }
            }
            inner += '<div style="font-size:9px;opacity:0.65;margin-top:4px;text-align:right;">' + esc(formatChatTime(m.Created_At)) + '</div>';
            if (sys) {
                html += '<div style="display:flex;justify-content:center;"><div style="font-size:10px;color:var(--text-secondary);background:var(--bg-primary);border:1px solid var(--border-color);border-radius:10px;padding:4px 10px;max-width:90%;">' + inner + '</div></div>';
            } else {
                html += '<div style="display:flex;justify-content:' + align + ';">'
                    + '<div data-msgid="' + id + '" data-msgtext="' + esc(m.Message || '') + '" onclick="if(typeof setChatReply===\'function\'&&!event.target.closest(\'img,a\'))setChatReply(' + id + ',this.getAttribute(\'data-msgtext\'))" '
                    + 'style="max-width:75%;padding:8px 10px;font-size:12px;line-height:1.4;cursor:pointer;' + bubble + '">' + inner + '</div></div>';
            }
        });
        if (html) box.insertAdjacentHTML('beforeend', html);
        if (firstLoad || nearBottom) box.scrollTop = box.scrollHeight;
    }

    function markCashierRead() {
        if (CashierChat.customerId <= 0) return;
        const fd = new FormData();
        fd.append('customer_id', CashierChat.customerId);
        fd.append('sender_type', 'CUSTOMER');
        fd.append('csrf_token', cashierChatCsrf());
        fetch('chat_staff_api.php?action=mark_read', { method: 'POST', credentials: 'include', body: fd })
            .then(() => { refreshCashierUnread(); })
            .catch(() => {});
    }

    window.sendCashierChatMessage = function (e) {
        if (e) { e.preventDefault(); }
        if (CashierChat.sending || CashierChat.customerId <= 0) return false;
        const input = document.getElementById('cashierChatInput');
        const fileInput = document.getElementById('cashierChatAttachment');
        const text = input ? input.value.trim() : '';
        const hasFile = fileInput && fileInput.files && fileInput.files.length > 0;
        if (!text && !hasFile) return false;
        CashierChat.sending = true;
        const fd = new FormData();
        fd.append('customer_id', CashierChat.customerId);
        if (CashierChat.orderId) fd.append('order_id', CashierChat.orderId);
        if (CashierChat.saleId) fd.append('sale_id', CashierChat.saleId);
        fd.append('message', text);
        if (CashierChat.replyTo) fd.append('reply_to', CashierChat.replyTo);
        if (hasFile) fd.append('attachment', fileInput.files[0]);
        fd.append('csrf_token', cashierChatCsrf());
        fetch('chat_staff_api.php?action=send', { method: 'POST', credentials: 'include', body: fd })
            .then(res => res.json())
            .then(data => {
                CashierChat.sending = false;
                if (data && data.success) {
                    if (input) { input.value = ''; input.style.height = 'auto'; }
                    clearCashierChatAttachment();
                    cancelChatReply(true);
                    fetchCashierMessages(true);
                    loadCashierConversations();
                } else if (data && data.code === 'FILE_TOO_LARGE') {
                    clearCashierChatAttachment();
                    showCashierChatLimitModal();
                } else if (typeof showToast === 'function') {
                    showToast((data && data.error) || 'Failed to send message.', 'error');
                }
            })
            .catch(() => {
                CashierChat.sending = false;
                if (typeof showToast === 'function') showToast('Network error sending message.', 'error');
            });
        return false;
    };

    window.closeCashierChat = function () {
        stopChatPolling();
        CashierChat.customerId = 0;
        CashierChat.orderId = null;
        CashierChat.saleId = 0;
        CashierChat.customerName = '';
        CashierChat.orderLabel = '';
        CashierChat.lastMsgId = 0;
        CashierChat.replyTo = null;
        const cid = document.getElementById('cashierChatCustomerId');
        const oid = document.getElementById('cashierChatOrderId');
        if (cid) cid.value = '';
        if (oid) oid.value = '';
        const headEl = document.getElementById('chatAreaHeader');
        const inputEl = document.getElementById('chatAreaInput');
        if (headEl) headEl.style.display = 'none';
        if (inputEl) inputEl.style.display = 'none';
        const box = document.getElementById('chatAreaMessages');
        if (box) {
            box.innerHTML = '<div style="text-align:center;padding:40px 16px;color:var(--text-secondary);">'
                + '<i class="fas fa-comment-dots" style="font-size:2.5rem;opacity:0.15;margin-bottom:10px;display:block;"></i>'
                + '<p style="margin:0;font-size:13px;font-weight:600;">Select a customer conversation</p>'
                + '<p style="margin:4px 0 0;font-size:11px;">Search for a customer or click a conversation from the list</p></div>';
        }
        loadCashierConversations();
    };

    window.loadCashierConversations = function () {
        const list = document.getElementById('chatConvItems');
        if (!list) return;
        fetch('chat_staff_api.php?action=conversations', { credentials: 'include' })
            .then(res => res.json())
            .then(data => {
                if (!data || !data.success || !Array.isArray(data.conversations) || !data.conversations.length) {
                    list.innerHTML = '<div style="padding:30px 14px;text-align:center;color:var(--text-secondary);">'
                        + '<i class="fas fa-comments" style="font-size:1.8rem;opacity:0.2;margin-bottom:8px;"></i>'
                        + '<p style="margin:0;font-size:11px;">No conversations yet</p></div>';
                    return;
                }
                let html = '';
                data.conversations.forEach(c => {
                    const cid = parseInt(c.customer_id, 10) || 0;
                    const threads = c.conversations || [];
                    if (!threads.length) return;
                    // One row per customer: show only their most recent thread
                    // (backend orders newest first). This keeps the active
                    // thread identical to what find-or-create opens/sends in.
                    const recent = threads[0];
                    const active = (cid === CashierChat.customerId) ? 'background:rgba(193,27,23,0.08);border-color:#c11b17;' : '';
                    const label = recent.order_id ? 'Order #' + recent.order_id : 'General chat';
                    const unread = threads.reduce((s, t) => s + (parseInt(t.unread_count, 10) || 0), 0);
                    html += '<div data-cid="' + cid + '" onclick="openCashierConversation(' + cid + ',{orderId:' + (recent.order_id ? recent.order_id : 'null') + ',customerName:\'' + esc(c.customer_name).replace(/'/g, "\\'") + '\',orderLabel:\'' + esc(label).replace(/'/g, "\\'") + '\'})" '
                        + 'style="padding:10px 12px;border-bottom:1px solid var(--border-color);cursor:pointer;display:flex;gap:8px;align-items:center;' + active + '">'
                        + '<div style="width:30px;height:30px;border-radius:50%;background:rgba(193,27,23,0.12);display:flex;align-items:center;justify-content:center;flex-shrink:0;">'
                        + '<i class="fas fa-user" style="color:#c11b17;font-size:11px;"></i></div>'
                        + '<div style="min-width:0;flex:1;">'
                        + '<div style="font-weight:700;font-size:11px;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(c.customer_name) + '</div>'
                        + '<div style="font-size:10px;color:var(--text-secondary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(label) + ' · ' + esc(recent.last_message || '') + '</div>'
                        + '</div>'
                        + (unread > 0 ? '<div style="background:#ef4444;color:#fff;border-radius:10px;font-size:9px;font-weight:700;padding:1px 7px;flex-shrink:0;">' + unread + '</div>' : '')
                        + '</div>';
                });
                list.innerHTML = html || '<div style="padding:30px 14px;text-align:center;color:var(--text-secondary);"><p style="margin:0;font-size:11px;">No conversations yet</p></div>';
            })
            .catch(() => {});
    };

    window.searchChatCustomers = function (q) {
        const list = document.getElementById('chatConvItems');
        if (!list) return;
        q = String(q == null ? '' : q).trim();
        if (q.length < 2) {
            loadCashierConversations();
            return;
        }
        fetch('chat_staff_api.php?action=search_customers&q=' + encodeURIComponent(q), { credentials: 'include' })
            .then(res => res.json())
            .then(data => {
                if (!data || !data.success || !Array.isArray(data.customers) || !data.customers.length) {
                    list.innerHTML = '<div style="padding:30px 14px;text-align:center;color:var(--text-secondary);"><p style="margin:0;font-size:11px;">No customers found</p></div>';
                    return;
                }
                let html = '';
                data.customers.forEach(c => {
                    const cid = parseInt(c.Customer_ID, 10) || 0;
                    const nm = c.display_name || ((c.First_Name || '') + ' ' + (c.Last_Name || '')).trim() || 'Customer';
                    const unread = parseInt(c.unread_count, 10) || 0;
                    html += '<div data-cid="' + cid + '" onclick="openCashierConversation(' + cid + ',{customerName:\'' + esc(nm).replace(/'/g, "\\'") + '\'})" '
                        + 'style="padding:10px 12px;border-bottom:1px solid var(--border-color);cursor:pointer;display:flex;gap:8px;align-items:center;">'
                        + '<div style="width:30px;height:30px;border-radius:50%;background:rgba(193,27,23,0.12);display:flex;align-items:center;justify-content:center;flex-shrink:0;">'
                        + '<i class="fas fa-user" style="color:#c11b17;font-size:11px;"></i></div>'
                        + '<div style="min-width:0;flex:1;">'
                        + '<div style="font-weight:700;font-size:11px;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(nm) + '</div>'
                        + '<div style="font-size:10px;color:var(--text-secondary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(c.Email || c.Contact_Number || '') + '</div>'
                        + '</div>'
                        + (unread > 0 ? '<div style="background:#ef4444;color:#fff;border-radius:10px;font-size:9px;font-weight:700;padding:1px 7px;flex-shrink:0;">' + unread + '</div>' : '')
                        + '</div>';
                });
                list.innerHTML = html;
            })
            .catch(() => {});
    };

    window.setChatReply = function (msgId, text) {
        CashierChat.replyTo = parseInt(msgId, 10) || null;
        const prev = document.getElementById('chatReplyPreview');
        const prevText = document.getElementById('chatReplyPreviewText');
        if (prev && prevText && CashierChat.replyTo) {
            prevText.textContent = 'Replying to: ' + String(text || '').slice(0, 120);
            prev.style.display = 'block';
            const input = document.getElementById('cashierChatInput');
            if (input) input.focus();
        } else {
            cancelChatReply(true);
        }
    };

    window.cancelChatReply = function (silent) {
        CashierChat.replyTo = null;
        const prev = document.getElementById('chatReplyPreview');
        if (prev) prev.style.display = 'none';
    };

    window.previewCashierChatAttachment = function (input) {
        const prev = document.getElementById('cashierChatAttachmentPreview');
        const thumb = document.getElementById('cashierChatAttachmentThumbnail');
        const nameEl = document.getElementById('cashierChatAttachmentName');
        if (!input || !input.files || !input.files.length) {
            clearCashierChatAttachment();
            return;
        }
        const file = input.files[0];
        const maxFileSize = 15 * 1024 * 1024;
        if (file.size > maxFileSize) {
            input.value = '';
            clearCashierChatAttachment();
            showCashierChatLimitModal();
            return;
        }
        // Mirror the backend allow-list so unsupported files are rejected in
        // the composer itself (the server still re-validates on send).
        const allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/webm', 'video/quicktime'];
        if (allowedTypes.indexOf(file.type) === -1) {
            if (typeof showToast === 'function') showToast('Unsupported file. Only images (JPG, PNG, GIF, WebP) and videos (MP4, WebM, MOV) are allowed.', 'error');
            input.value = '';
            clearCashierChatAttachment();
            return;
        }
        if (nameEl) nameEl.textContent = file.name;
        if (thumb) {
            if (file.type.indexOf('image/') === 0) {
                const url = URL.createObjectURL(file);
                thumb.innerHTML = '<img src="' + url + '" style="width:100%;height:100%;object-fit:cover;" onload="URL.revokeObjectURL(\'' + url + '\')">';
            } else {
                thumb.innerHTML = '<i class="fas fa-video"></i>';
            }
        }
        if (prev) prev.style.display = 'flex';
    };

    window.showCashierChatLimitModal = function () {
        const modal = document.getElementById('cashierChatLimitModal');
        if (modal) modal.style.display = 'flex';
    };

    window.closeCashierChatLimitModal = function () {
        const modal = document.getElementById('cashierChatLimitModal');
        if (modal) modal.style.display = 'none';
    };

    window.clearCashierChatAttachment = function () {
        const fileInput = document.getElementById('cashierChatAttachment');
        const prev = document.getElementById('cashierChatAttachmentPreview');
        if (fileInput) fileInput.value = '';
        if (prev) prev.style.display = 'none';
    };

    // Staff typing indicator (throttled) so customers see "staff is typing".
    window.sendCashierTyping = function () {
        if (!hasChatPanel() || CashierChat.customerId <= 0) return;
        const now = Date.now();
        if (now - CashierChat.typingAt < 3000) return;
        CashierChat.typingAt = now;
        const fd = new FormData();
        fd.append('customer_id', CashierChat.customerId);
        fd.append('order_id', CashierChat.orderId || 0);
        fetch('typing_staff_api.php?action=set', { method: 'POST', credentials: 'include', body: fd }).catch(() => {});
    };

    function refreshCashierUnread() {
        if (!hasChatPanel()) return;
        fetch('chat_staff_api.php?action=unread', { credentials: 'include' })
            .then(res => res.json())
            .then(data => {
                const n = (data && data.success) ? (parseInt(data.count, 10) || 0) : 0;
                const tabBadge = document.getElementById('chatUnreadBadge');
                const totalBadge = document.getElementById('chatTotalUnread');
                if (tabBadge) {
                    tabBadge.textContent = n > 99 ? '99+' : String(n);
                    tabBadge.style.display = n > 0 ? 'inline-block' : 'none';
                }
                if (totalBadge) {
                    totalBadge.textContent = n > 99 ? '99+' : String(n);
                    totalBadge.style.display = n > 0 ? 'inline-block' : 'none';
                }
            })
            .catch(() => {});
    }
    window.refreshCashierUnread = refreshCashierUnread;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            if (hasChatPanel()) {
                refreshCashierUnread();
                setInterval(() => { if (hasChatPanel()) refreshCashierUnread(); }, 20000);
                window.addEventListener('resize', () => { fitCashierChatPanel(); });
            }
        });
    } else if (hasChatPanel()) {
        refreshCashierUnread();
        setInterval(() => { if (hasChatPanel()) refreshCashierUnread(); }, 20000);
        window.addEventListener('resize', () => { fitCashierChatPanel(); });
    }
})();
