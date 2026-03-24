function togglePassword(fieldId = 'Password', iconId = 'eye-icon') {
    const passwordField = document.getElementById(fieldId);
    const eyeIcon = document.getElementById(iconId);
    if (!passwordField || !eyeIcon) return;

    if (passwordField.type === 'password') {
        passwordField.type = 'text';
    } else {
        passwordField.type = 'password';
    }
}

// Toggle Sidebar for Mobile
function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    sidebar.classList.toggle('active');
}

// Close sidebar when clicking outside on mobile
document.addEventListener('click', function (event) {
    const sidebar = document.getElementById('sidebar');
    const menuToggle = document.querySelector('.menu-toggle');

    if (sidebar && menuToggle && window.innerWidth <= 768) {
        if (!sidebar.contains(event.target) && !menuToggle.contains(event.target)) {
            sidebar.classList.remove('active');
        }
    }
});

function updateDateTime() {
    const dateTimeElement = document.getElementById('dateTime');
    if (!dateTimeElement) return;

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

// Smooth scroll for anchor links
document.querySelectorAll('a[href^="#"]').forEach(anchor => {
    anchor.addEventListener('click', function (e) {
        e.preventDefault();
        const target = document.querySelector(this.getAttribute('href'));
        if (target) {
            target.scrollIntoView({
                behavior: 'smooth',
                block: 'start'
            });
        }
    });
});

// Add loading animation
window.addEventListener('load', function () {
    document.body.classList.add('loaded');

    // Auto-print receipt on POS page if sale just completed
    if (window.posReceiptReady === true) {
        setTimeout(function () {
            window.print();
        }, 350);
    }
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

// ========================================
// INVENTORY PAGE JAVASCRIPT ONLY
// ========================================

function adjustStock(variantId, sku, currentStock, productName) {
    document.getElementById('variant_id').value = variantId;
    document.getElementById('sku_display').value = sku;
    document.getElementById('current_stock').value = currentStock;
    document.getElementById('product_name').value = productName;
    document.getElementById('quantity').value = '';
    openAdjustModal();
}

function openAdjustModal() {
    const modal = document.getElementById('adjustModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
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
    const modal = document.getElementById('historyModal');
    const content = document.getElementById('historyContent');

    if (!modal || !content) {
        alert('Stock history for: ' + sku + '\n\n(Feature coming soon)\n\nThis will show:\n- All stock adjustments\n- Date and time\n- Quantity changes\n- Reason/notes\n- User who made changes');
        return;
    }

    // Show loading
    content.innerHTML = '<div style="text-align:center;padding:40px;"><i class="fas fa-spinner fa-spin" style="font-size:2em;color:#1abc9c;"></i><p style="margin-top:15px;">Loading history...</p></div>';
    modal.style.display = 'block';

    // TODO: Fetch actual history from database
    // For now, show placeholder
    setTimeout(() => {
        content.innerHTML = `
            <div style="padding:20px;">
                <h3 style="margin-bottom:15px;color:#2c3e50;">Stock History for ${sku}</h3>
                <div style="text-align:center;padding:40px;color:#95a5a6;">
                    <i class="fas fa-history" style="font-size:3em;margin-bottom:15px;opacity:0.3;"></i>
                    <p style="margin:0;">No transaction history available yet.</p>
                    <small style="display:block;margin-top:10px;">Stock adjustments will be logged here.</small>
                </div>
            </div>
        `;
    }, 500);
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
            const quantity = parseInt(adjustForm.querySelector('[name="quantity"]').value);
            const adjustmentType = adjustForm.querySelector('[name="adjustment_type"]').value;
            const currentStock = parseInt(document.getElementById('current_stock').value);

            // Validate quantity
            if (isNaN(quantity) || quantity < 0) {
                alert('Please enter a valid quantity (0 or greater)');
                e.preventDefault();
                return false;
            }

            // Warn if removing more than current stock
            if (adjustmentType === 'remove' && quantity > currentStock) {
                if (!confirm(`Warning: Removing ${quantity} from current stock of ${currentStock} will result in ${currentStock - quantity} stock.\n\nContinue anyway?`)) {
                    e.preventDefault();
                    return false;
                }
            }

            // Confirm large adjustments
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

    // Success redirect logic for login
    const successAlert = document.getElementById('login-success');
    if (successAlert && successAlert.dataset.redirect === 'true') {
        setTimeout(() => {
            window.location.href = 'login.php';
        }, 2000);
    }
});

// ========================================
// LOGIN & MODAL FUNCTIONS
// ========================================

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
    toast.innerHTML = `
        <i class="${icons[type] || icons.info}" style="color:${c.icon}; font-size:18px;"></i>
        <span style="flex:1;">${message}</span>
        <span style="cursor:pointer; font-size:18px; color:${c.text}; opacity:0.6;" onclick="this.parentElement.remove()">&times;</span>
    `;
    toast.style.cssText = `
        position: fixed; top: 20px; left: 50%; transform: translateX(-50%);
        z-index: 99999; display: flex; align-items: center; gap: 12px;
        padding: 14px 22px; min-width: 350px; max-width: 600px;
        background: ${c.bg}; border: 1px solid ${c.border}; border-left: 4px solid ${c.border};
        color: ${c.text}; border-radius: 8px; font-size: 14px; font-weight: 500;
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

                html += `
                    <tr>
                        <td><strong>${variant.SKU}</strong></td>
                        <td>${variant.Size} ${variant.Size_Unit}</td>
                        <td>${variant.Color_Name}</td>
                        <td>
                            <span class="stock-badge ${stockClass}">
                                ${variant.Stock} units
                            </span>
                        </td>
                    </tr>
                `;
            });

            html += `
                        </tbody>
                    </table>
                </div>
            `;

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
                radios.forEach(r => { if(r.value === currentOrderType) r.checked = true; });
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
            
            if (cart.length > 0 || hasDiscount) {
                updateCart();
            }
        }, 100);
    } catch(e) {
        console.error("Error restoring cart state:", e);
    }
}

function saveCartState() {
    if (typeof initialCartState === 'undefined') return; // Not on POS page
    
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
    if (!cartCountBadge) cartCountBadge = document.querySelector('.cart-count-badge');
    if (!checkoutBtn) checkoutBtn = document.getElementById('checkoutBtn');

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

    // Promo Calculation logic
    let promoDiscountTotal = 0;
    const itemsWithPromos = cart.map(item => {
        // Find product ID from variantsData
        const vData = typeof variantsData !== 'undefined' ? variantsData.find(v => v.Variant_ID == item.variant_id) : null;
        const productId = vData ? vData.Product_ID : null;
        
        // Find best active promo for this product
        let bestPromo = null;
        if (productId && typeof activePromos !== 'undefined') {
            bestPromo = activePromos.find(p => {
                const pids = (p.Product_IDs || '').split(',');
                return pids.includes(productId.toString());
            });
        }
        
        let itemDiscount = 0;
        let itemPromoName = '';
        
        if (bestPromo) {
            itemPromoName = bestPromo.Promo_Name;
            if (bestPromo.Discount_Type === 'PERCENTAGE') {
                itemDiscount = (item.price * item.quantity) * (parseFloat(bestPromo.Discount_Value) / 100);
            } else if (bestPromo.Discount_Type === 'FIXED') {
                itemDiscount = parseFloat(bestPromo.Discount_Value) * item.quantity;
            } else if (bestPromo.Discount_Type === 'B1T1') {
                const freeQty = Math.floor(item.quantity / 2);
                itemDiscount = freeQty * item.price;
            }
        }
        
        promoDiscountTotal += itemDiscount;
        return { ...item, promoName: itemPromoName, discount: itemDiscount };
    });

    itemsWithPromos.forEach((item, index) => {
        subtotal += (item.price * item.quantity);
        totalQty += item.quantity;

        html += `
            <div class="cart-item-v2">
                <div class="item-img-mini">
                    <span style="font-size: 1.2rem;">👟</span>
                </div>
                <div class="cart-item-info-v2">
                    <div class="cart-item-name-v2">${item.brand} ${item.name}</div>
                    <div class="cart-item-meta-v2">${item.variant_display}</div>
                    <div class="cart-item-price-v2">₱${(item.price * item.quantity).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                    ${item.promoName ? `<div style="font-size:10px; color:#27ae60; font-weight:700;"><i class="fas fa-tag"></i> ${item.promoName} (-₱${item.discount.toFixed(2)})</div>` : ''}
                </div>
                <div class="cart-item-controls-v2">
                    <button class="qty-btn-v2" data-action="decrease" data-index="${index}"><i class="fas fa-minus"></i></button>
                    <span class="qty-val-v2">${item.quantity}</span>
                    <button class="qty-btn-v2 plus" data-action="increase" data-index="${index}"><i class="fas fa-plus"></i></button>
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
    const netTotal = Math.max(0, subtotal - manualDiscount - promoDiscountTotal);

    cartContainer.innerHTML = html;
    cartGrandTotal.textContent = '₱' + netTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 });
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

function verifyPasswordAction() {
    const password = document.getElementById('confirmPasswordInput').value;
    const errorDisp = document.getElementById('passwordError');

    if (!password) {
        errorDisp.textContent = 'Please enter your password.';
        errorDisp.style.display = 'block';
        return;
    }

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
            }
        })
        .catch(err => {
            console.error('Password verification error:', err);
            errorDisp.textContent = 'System error. Please try again.';
            errorDisp.style.display = 'block';
        });
}

function closePasswordModal() {
    const modal = document.getElementById('passwordModal');
    if (modal) modal.style.display = 'none';
    pendingPasswordAction = null;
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

    modal.style.display = 'block';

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

// ============================================
// CART MANAGEMENT
// ============================================

function addToCart(variantId, productBrand, productName, variantDisplay, price, stock) {
    showConfirmModal(
        `Add "${productBrand} ${productName}" (${variantDisplay}) to cart?`,
        function () {
            const existingIndex = cart.findIndex(item => item.variant_id === variantId);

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
                cart.push({
                    variant_id: variantId,
                    brand: productBrand,
                    name: productName,
                    variant_display: variantDisplay,
                    price: price,
                    quantity: 1,
                    max_stock: stock
                });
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
    showPasswordModal(
        'Are you sure you want to clear the entire cart? This action is monitored.',
        function () {
            cart = [];
            updateCart();
            showSuccessAlert('Cart cleared successfully.');
        },
        'CLEAR_CART',
        `Cleared ${cart.length} items`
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

function openVariantModal(productId, brand, name) {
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

    const variants = variantsData.filter(v => v.Product_ID == productId);
    const uniqueSizes = [...new Set(variants.map(v => v.Size ? `${v.Size}${v.Size_Unit || ''}` : 'N/A'))];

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
        return v.Product_ID == currentProductData.productId && variantSize === size;
    });

    let html = '';
    variants.forEach(variant => {
        const stock = parseInt(variant.Quantity_In_Stock);
        const color = variant.Color_Name || 'N/A';
        const stockClass = stock === 0 ? 'out' : (stock <= 5 ? 'low' : '');
        const oos = stock === 0 ? 'out-of-stock' : 'add-to-cart-trigger';
        const colorData = `data-variant-id="${variant.Variant_ID}" data-color="${color.replace(/"/g, '&quot;')}" data-price="${variant.Selling_Price}" data-stock="${stock}"`;
        const stockLabel = stock === 0 ? 'Out of Stock' : (stock <= 5 ? '⚠ Low Stock' : 'In Stock');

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
            
            // Recalculate Promo Discount for summary (matching updateCart logic)
            let promoDiscountTotal = 0;
            cart.forEach(item => {
                const vData = typeof variantsData !== 'undefined' ? variantsData.find(v => v.Variant_ID == item.variant_id) : null;
                const productId = vData ? vData.Product_ID : null;
                let bestPromo = null;
                if (productId && typeof activePromos !== 'undefined') {
                    bestPromo = activePromos.find(p => {
                        const pids = (p.Product_IDs || '').split(',');
                        return pids.includes(productId.toString());
                    });
                }
                if (bestPromo) {
                    if (bestPromo.Discount_Type === 'PERCENTAGE') {
                        promoDiscountTotal += (item.price * item.quantity) * (parseFloat(bestPromo.Discount_Value) / 100);
                    } else if (bestPromo.Discount_Type === 'FIXED') {
                        promoDiscountTotal += parseFloat(bestPromo.Discount_Value) * item.quantity;
                    } else if (bestPromo.Discount_Type === 'B1T1') {
                        const freeQty = Math.floor(item.quantity / 2);
                        promoDiscountTotal += freeQty * item.price;
                    }
                }
            });

            const manualDiscount = discountFromPercent + discountFixed;
            const totalDiscount = manualDiscount + promoDiscountTotal; // COMBINED
            const netTotal = Math.max(0, subtotal - totalDiscount);

            // Build cart summary rows
            let cartRows = '';
            cart.forEach(item => {
                cartRows += `
                    <div class="summary-row">
                        <span>${item.brand} ${item.name} <small style="opacity:0.6">${item.variant_display}</small></span>
                        <span>₱${(item.price * item.quantity).toFixed(2)}</span>
                    </div>`;
            });

            // Suggested amounts removed as per user request
            const commonLayout = `
                <div class="checkout-summary-receipt">
                    <div class="receipt-header">
                        <i class="fas fa-shopping-cart"></i>
                        <h4>Order Summary</h4>
                    </div>
                    <div class="receipt-items">
                        ${cartRows}
                    </div>
                        <div class="summary-line">
                            <span>Subtotal</span>
                            <span>₱${subtotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
                        </div>
                        ${promoDiscountTotal > 0 ? `<div class="summary-line" style="color:#27ae60; font-weight:600;"><span><i class="fas fa-tag"></i> Promo Discount</span><span>-₱${promoDiscountTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>` : ''}
                        ${discountFromPercent > 0 ? `<div class="summary-line discount"><span>Added Discount (${discountPercentage}%)</span><span>-₱${discountFromPercent.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>` : ''}
                        ${discountFixed > 0 ? `<div class="summary-line discount"><span>Added Fixed Discount</span><span>-₱${discountFixed.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span></div>` : ''}
                        <div class="receipt-line grand-total">
                            <span>Total</span>
                            <span>₱${netTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
                        </div>
                    </div>
                </div>
            `;

            if (currentOrderType === 'walk-in') {
                checkoutType.textContent = '🚶 Walk-in Customer';
                checkoutContent.innerHTML = `
                    ${commonLayout}
                    <form id="checkoutForm">
                        <input type="hidden" name="order_type" value="walk-in">
                        <input type="hidden" name="total_amount" value="${subtotal}">
                        <input type="hidden" name="net_amount" value="${netTotal}">
                        <input type="hidden" name="discount_amount" value="${manualDiscount}">
                        <input type="hidden" name="promo_discount" value="${promoDiscountTotal}">
                        <input type="hidden" name="discount_type" value="${discountPercentage > 0 ? 'PERCENT' : 'FIXED'}">
                        <input type="hidden" name="discount_value" value="${discountPercentage > 0 ? discountPercentage : discountFixed}">

                        <div class="checkout-section-title">Payment Details</div>

                        <div class="checkout-form-group">
                            <label>Payment Method</label>
                            <select name="payment_method" required onchange="toggleReferenceField(this.value)">
                                <option value="CASH">💵 Cash</option>
                                <option value="GCASH">📱 GCash</option>
                                <option value="BANK_TRANSFER">🏦 Bank Transfer</option>
                            </select>
                        </div>

                        <div class="checkout-form-group" id="refNumGroup" style="display:none;">
                            <label>Reference Number</label>
                            <input type="text" name="reference_number" placeholder="GCash / Bank ref number">
                        </div>

                        <div class="checkout-form-group">
                            <label>Amount Paid</label>
                            <input type="number" name="amount_paid" id="amountPaid" step="0.01" min="${netTotal}" required
                                   placeholder="₱0.00" oninput="calculateChange(${netTotal})">
                        </div>

                        <div class="change-display" id="changeDisplay">
                            <div class="change-row">
                                <span><i class="fas fa-coins"></i> Change:</span>
                                <span id="changeAmount">₱0.00</span>
                            </div>
                        </div>

                        <div class="insufficient-warning" id="insufficientWarning">
                            <strong><i class="fas fa-exclamation-triangle"></i> Insufficient Payment</strong>
                            Please enter at least ₱${netTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                        </div>

                        <button type="button" class="complete-btn" onclick="completeSale()" id="completeSaleBtn" disabled>
                            <i class="fas fa-check-circle"></i> Complete Sale
                        </button>
                    </form>
                `;
            } else {
                checkoutType.textContent = '📦 Online Order';
                checkoutContent.innerHTML = `
                    ${commonLayout}
                    <form id="checkoutForm">
                        <input type="hidden" name="order_type" value="online">
                        <input type="hidden" name="total_amount" value="${subtotal}">
                        <input type="hidden" name="net_amount" value="${netTotal}">
                        <input type="hidden" name="discount_amount" value="${manualDiscount}">
                        <input type="hidden" name="promo_discount" value="${promoDiscountTotal}">
                        <input type="hidden" name="discount_type" value="${discountPercentage > 0 ? 'PERCENT' : 'FIXED'}">
                        <input type="hidden" name="discount_value" value="${discountPercentage > 0 ? discountPercentage : discountFixed}">

                        <div class="checkout-section-title">Customer Info</div>

                        <div class="checkout-form-group">
                            <label>Customer Name</label>
                            <input type="text" name="customer_name" required placeholder="Full Name">
                        </div>
                        <div class="checkout-form-group">
                            <label>Facebook Link</label>
                            <input type="text" name="fb_link" required placeholder="facebook.com/...">
                        </div>
                        <div class="checkout-form-group">
                            <label>Contact Number</label>
                            <input type="text" name="contact_number" required placeholder="09XXXXXXXXX"
                                   pattern="[0-9]{11}">
                        </div>
                        <div class="checkout-form-group">
                            <label>Delivery Address</label>
                            <textarea name="address" required placeholder="Complete delivery address"></textarea>
                        </div>

                        <div class="checkout-section-title">Payment Details</div>

                        <div class="checkout-form-group">
                            <label>Payment Method</label>
                            <select name="payment_method" required onchange="toggleReferenceField(this.value)">
                                <option value="COD">📦 Cash on Delivery (COD)</option>
                                <option value="GCASH">📱 GCash</option>
                                <option value="BANK_TRANSFER">🏦 Bank Transfer</option>
                            </select>
                        </div>
                        <div class="checkout-form-group" id="refNumGroup" style="display:none;">
                            <label>Reference Number</label>
                            <input type="text" name="reference_number" placeholder="GCash / Bank ref number">
                        </div>
                        <div class="checkout-form-group">
                            <label>Amount Paid</label>
                            <input type="number" name="amount_paid" id="amountPaid" step="0.01" min="${netTotal}" required
                                   placeholder="₱0.00" oninput="calculateChange(${netTotal})">
                        </div>

                        <div class="change-display" id="changeDisplay">
                            <div class="change-row">
                                <span><i class="fas fa-coins"></i> Change:</span>
                                <span id="changeAmount">₱0.00</span>
                            </div>
                        </div>

                        <div class="insufficient-warning" id="insufficientWarning">
                            <strong><i class="fas fa-exclamation-triangle"></i> Insufficient Payment</strong>
                            Please enter at least ₱${netTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                        </div>

                        <button type="button" class="complete-btn" onclick="completeSale()" id="completeSaleBtn" disabled>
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

function setQuickAmount(amount) {
    const input = document.getElementById('amountPaid');
    if (input) {
        input.value = amount;
        input.dispatchEvent(new Event('input'));
    }
}

function toggleReferenceField(method) {
    const refGroup = document.getElementById('refNumGroup');
    if (refGroup) {
        refGroup.style.display = (method === 'GCASH' || method === 'BANK_TRANSFER') ? 'block' : 'none';
    }
}

function closeCheckoutModal() {
    const modal = document.getElementById('checkoutModal');
    if (modal) modal.style.display = 'none';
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

    if (paid === 0) {
        changeDisp.style.display = 'none';
        warnDisp.style.display = 'none';
        completeBtn.disabled = true;
    } else if (change >= 0) {
        // Strict Denomination Check
        if (!isValidDenomination(paid, total)) {
            warnDisp.style.display = 'block';
            warnDisp.innerHTML = `<strong><i class="fas fa-exclamation-triangle"></i> Invalid Amount</strong><br>Please enter a valid and realistic payment amount.`;
            warnDisp.style.backgroundColor = '#fff3cd';
            warnDisp.style.color = '#856404';
            completeBtn.disabled = true;
            changeDisp.style.display = 'none';
            return;
        }

        if (paid > total + 500 && paid > total * 1.3) {
            warnDisp.style.display = 'block';
            warnDisp.innerHTML = `<strong><i class="fas fa-exclamation-triangle"></i> Unrealistic Payment</strong><br>Amount ₱${paid.toLocaleString()} seems too high for a ₱${total.toLocaleString()} bill. (Change would be ₱${change.toLocaleString()})`;
            warnDisp.style.backgroundColor = '#fff3cd';
            warnDisp.style.color = '#856404';
            completeBtn.disabled = true;
            changeDisp.style.display = 'none';
            return;
        }

        changeDisp.style.display = 'block';
        changeAmt.textContent = '₱' + change.toLocaleString('en-PH', { minimumFractionDigits: 2 });
        warnDisp.style.display = 'none';
        completeBtn.disabled = false;
    } else {
        changeDisp.style.display = 'none';
        warnDisp.style.display = 'block';
        warnDisp.innerHTML = `<strong><i class="fas fa-exclamation-triangle"></i> Insufficient Payment</strong><br>Please enter at least ₱${total.toLocaleString('en-PH', { minimumFractionDigits: 2 })}`;
        completeBtn.disabled = true;
    }
}

/**
 * Philippine Currency Validation
 */
function isValidDenomination(amount, total) {
    if (amount <= 0) return false;

    // Allowed values: Exact, Next 100, Next 500, Next 1000
    const allowed = [
        total,
        Math.ceil(total / 100) * 100,
        Math.ceil(total / 500) * 500,
        Math.ceil(total / 1000) * 1000
    ];

    return allowed.some(a => Math.abs(a - amount) < 0.01);
}

// Auto-round field on blur
document.body.addEventListener('blur', function (e) {
    if (e.target.id === 'amountPaid') {
        const input = e.target;
        const paid = parseFloat(input.value) || 0;

        // We only care if they've paid at least something
        if (paid > 0) {
            const netTotal = parseFloat(document.querySelector('input[name="total_amount"]')?.value) || 0;
            if (netTotal > 0 && !isValidDenomination(paid, netTotal)) {
                // Find the closest valid denomination that is >= paid
                const allowed = [
                    netTotal,
                    Math.ceil(netTotal / 100) * 100,
                    Math.ceil(netTotal / 500) * 500,
                    Math.ceil(netTotal / 1000) * 1000
                ].filter(a => a >= netTotal).sort((a, b) => a - b);

                // Find the one closest to the current input
                let closest = allowed.reduce((prev, curr) =>
                    (Math.abs(curr - paid) < Math.abs(prev - paid) ? curr : prev)
                );

                if (closest !== paid) {
                    input.value = closest.toFixed(2);
                    input.dispatchEvent(new Event('input')); // Trigger change calculation
                }
            }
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

function completeSale() {
    showConfirmModal("Are you sure you want to complete this order?", function () {
        const form = document.getElementById('checkoutForm');
        if (!form) return;

        const formData = new FormData(form);
        const total = parseFloat(formData.get('total_amount'));
        const amountPaid = parseFloat(formData.get('amount_paid')) || 0;

        // ── STRICT PAYMENT VALIDATION (PH DENOMINATIONS) ──
        const netTotal = total;
        const allowed = [
            netTotal,
            Math.ceil(netTotal / 100) * 100,
            Math.ceil(netTotal / 500) * 500,
            Math.ceil(netTotal / 1000) * 1000
        ];

        // Insufficient payment check
        if (amountPaid < netTotal) {
            alert('Insufficient payment! Please enter at least ₱' + netTotal.toLocaleString());
            return;
        }

        // Rounding/Denomination check
        // We allow the exact amount or any of the calculated "Next" rounded values
        const isValidDenomination = allowed.some(a => Math.abs(a - amountPaid) < 0.01);

        if (!isValidDenomination) {
            const validList = [...new Set(allowed)].sort((a, b) => a - b)
                .map(a => `₱${a.toLocaleString()}`).join(', ');
            alert(`Invalid payment amount! Based on Philippine currency habits, please enter one of the following: ${validList}`);
            return;
        }

        // Sanity check: unusually large payment (e.g. accidental extra zero)
        const change = amountPaid - total;
        if (change > 5000 || amountPaid > (total * 3)) {
            if (!confirm(`Warning: The amount paid (₱${amountPaid.toLocaleString()}) results in change of ₱${change.toLocaleString()}. Is this correct?`)) {
                return;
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
            subtotal: (total + discountAmount).toFixed(2), // Total_Amount in logic below
            discount_value: discountValue,
            discount_type: discountType,
            discount_amount: discountAmount,
            net_amount: total.toFixed(2),
            amount_paid: formData.get('amount_paid'),
            payment_method: formData.get('payment_method'),
            reference_number: formData.get('reference_number') || '',
            cart_data: JSON.stringify(cartForSubmit)
        };

        if (formData.get('order_type') === 'online') {
            saleData.customer_data = JSON.stringify({
                fb_name: formData.get('customer_name'),
                contact: formData.get('contact_number'),
                fb_link: formData.get('fb_link'),
                address: formData.get('address')
            });
        }

        const submitForm = document.createElement('form');
        submitForm.method = 'POST';
        submitForm.action = 'pos.php';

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
        searchBox.addEventListener('input', function (e) {
            const term = e.target.value.toLowerCase();
            document.querySelectorAll('.product-card-v2').forEach(card => {
                const brand = (card.querySelector('.product-brand-v2')?.textContent || '').toLowerCase();
                const name = (card.querySelector('.product-name-v2')?.textContent || '').toLowerCase();
                const sku = (card.querySelector('.product-code-v2')?.textContent || '').toLowerCase();
                card.style.display = (brand.includes(term) || name.includes(term) || sku.includes(term)) ? 'flex' : 'none';
            });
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
                if (id) openVariantModal(id, brand, name);
            }
        });
    }

    const categoryTabs = document.querySelector('.category-tabs-v2');
    if (categoryTabs) {
        categoryTabs.addEventListener('click', function (e) {
            const btn = e.target.closest('.cat-tab');
            if (btn) {
                const categoryId = btn.getAttribute('data-category');
                if (categoryId) filterCategory(categoryId, btn);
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
    document.body.addEventListener('click', function (e) {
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

    // Ensure cart UI is initialized
    updateCart();
});

// ============================================
// UNIFIED WINDOW CLICK HANDLER
// ============================================

window.onclick = function (event) {
    const addModal = document.getElementById('addModal');
    const editModal = document.getElementById('editModal');
    const variantModal = document.getElementById('variantModal');
    const checkoutModal = document.getElementById('checkoutModal');
    const adjustModal = document.getElementById('adjustModal');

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
function openRequestModal() {
    document.getElementById('requestModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
}

/**
 * Close Request PO Modal
 */
function closeRequestModal() {
    document.getElementById('requestModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

/**
 * Quick Request PO from low stock alert
 */
function quickRequestPO(variantId, productName, costPrice) {
    openRequestModal();

    // Pre-fill the form
    const variantSelect = document.getElementById('variant_select');
    const costPriceInput = document.getElementById('cost_price');
    const qtyInput = document.querySelector('input[name="quantity"]');

    if (variantSelect) {
        variantSelect.value = variantId;
        updateCostPrice(); // This will set the cost price
    }

    // Suggest quantity (10 units by default)
    if (qtyInput) {
        qtyInput.value = 10;
        updateTotalCost();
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
    const costPrice = selectedOption.getAttribute('data-cost');
    const sku = selectedOption.getAttribute('data-sku');
    const stock = selectedOption.getAttribute('data-stock');

    const costPriceInput = document.getElementById('cost_price');
    if (costPrice && costPriceInput) {
        costPriceInput.value = parseFloat(costPrice).toFixed(2);
    }

    // Update total cost if quantity is set
    updateTotalCost();
}

/**
 * Calculate and display total cost
 */
function updateTotalCost() {
    const qtyInput = document.querySelector('input[name="quantity"]');
    const priceInput = document.getElementById('cost_price');
    const totalDisplay = document.getElementById('total_cost_display');
    const totalValue = document.getElementById('total_cost_value');

    if (!qtyInput || !priceInput || !totalDisplay || !totalValue) return;

    const qty = parseFloat(qtyInput.value) || 0;
    const price = parseFloat(priceInput.value) || 0;
    const total = qty * price;

    if (qty > 0 && price > 0) {
        totalValue.textContent = total.toFixed(2);
        totalDisplay.style.display = 'block';
    } else {
        totalDisplay.style.display = 'none';
    }
}

/**
 * Validate PO Form before submission
 */
function validatePOForm() {
    const variantSelect = document.getElementById('variant_select');
    const supplierSelect = document.getElementById('supplier_select');
    const qtyInput = document.querySelector('input[name="quantity"]');
    const costPriceInput = document.getElementById('cost_price');

    if (!variantSelect.value) {
        if (typeof showToast === 'function') showToast('Please select a product variant', 'error');
        return false;
    }

    if (!supplierSelect.value) {
        if (typeof showToast === 'function') showToast('Please select a supplier', 'error');
        return false;
    }

    const qty = parseInt(qtyInput.value);
    if (qty <= 0) {
        if (typeof showToast === 'function') showToast('Quantity must be greater than 0', 'error');
        return false;
    }

    const price = parseFloat(costPriceInput.value);
    if (price <= 0) {
        if (typeof showToast === 'function') showToast('Cost price must be greater than 0', 'error');
        return false;
    }

    // Direct submission, password is part of the form
    return true;
}

/**
 * Generic Password Confirm Variables
 */
let targetFormForPassword = null;

function openPasswordConfirmModal(formId, message, actionType) {
    targetFormForPassword = formId;
    document.getElementById('password_confirm_message').innerHTML = message;
    document.getElementById('generic_auth_password').value = '';

    const reasonGroup = document.getElementById('password_confirm_reason_group');
    const reasonInput = document.getElementById('password_confirm_reason');
    if (reasonGroup) {
        if (actionType === 'reject') {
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

function confirmActionWithPassword() {
    const password = document.getElementById('generic_auth_password').value.trim();
    if (!password) {
        showToast('Please enter your password to confirm.', 'error');
        return;
    }

    if (targetFormForPassword) {
        const form = document.getElementById(targetFormForPassword);

        // Handle Rejection Reason
        if (targetFormForPassword === 'rejectForm') {
            const reason = document.getElementById('password_confirm_reason').value.trim();
            if (!reason) {
                showToast('Please provide a reason for rejection.', 'error');
                document.getElementById('password_confirm_reason').focus();
                return;
            }
            const hiddenReason = document.getElementById('hidden_reject_reason');
            if (hiddenReason) hiddenReason.value = reason;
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
function openReceiveModal(poId, poNumber, qtyOrdered, qtyReceived) {
    document.getElementById('receive_po_id').value = poId;
    document.getElementById('receive_po_number').textContent = poNumber;
    document.getElementById('receive_qty_ordered').textContent = qtyOrdered;
    document.getElementById('receive_qty_received').textContent = qtyReceived;

    const remaining = qtyOrdered - qtyReceived;
    document.getElementById('receive_qty_remaining').textContent = remaining;

    const receiveQtyInput = document.getElementById('receive_quantity');
    receiveQtyInput.max = remaining;
    receiveQtyInput.value = remaining;

    document.getElementById('receiveModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
}

/**
 * Close Receive Modal
 */
function closeReceiveModal() {
    document.getElementById('receiveModal').style.display = 'none';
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

    // Add change listener for variant select
    const variantSelect = document.getElementById('variant_select');
    if (variantSelect) {
        variantSelect.addEventListener('change', updateCostPrice);
    }

    // Keyboard shortcuts
    document.addEventListener('keydown', function (e) {
        // Ctrl/Cmd + N - New Request
        if ((e.ctrlKey || e.metaKey) && e.key === 'n') {
            e.preventDefault();
            const requestBtn = document.querySelector('.btn-primary[onclick*="openRequestModal"]');
            if (requestBtn) {
                openRequestModal();
            }
        }

        // ESC - Close modals
        if (e.key === 'Escape') {
            closeRequestModal();
            closeReceiveModal();
            closeRejectModal();
            closePasswordConfirmModal();
        }
    });
});

/**
 * Close modal when clicking outside
 */
window.addEventListener('click', function (event) {
    const requestModal = document.getElementById('requestModal');
    const receiveModal = document.getElementById('receiveModal');
    const rejectModal = document.getElementById('rejectModal');
    const passwordModal = document.getElementById('passwordConfirmModal');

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
 * View sale details
 */
function viewSaleDetails(saleId) {
    window.location.href = 'sales.php?view=' + saleId;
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

function openRequestModal() {
    const modal = document.getElementById('requestModal');
    if (modal) {
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
}

function closeRequestModal() {
    const modal = document.getElementById('requestModal');
    if (modal) {
        modal.style.display = 'none';
        document.body.style.overflow = 'auto';
    }
}

function updateCostPrice() {
    const select = document.getElementById('variant_select');
    const costInput = document.getElementById('cost_price');
    const selectedOption = select.options[select.selectedIndex];

    if (selectedOption.value) {
        costInput.value = selectedOption.getAttribute('data-cost');
        updateTotalCost();
    } else {
        costInput.value = '';
        const totalDisplay = document.getElementById('total_cost_display');
        if (totalDisplay) totalDisplay.style.display = 'none';
    }
}

function updateTotalCost() {
    const qtyInput = document.querySelector('input[name="quantity"]');
    const costInput = document.getElementById('cost_price');
    const totalDisplay = document.getElementById('total_cost_display');
    const totalValue = document.getElementById('total_cost_value');

    if (qtyInput && costInput && totalDisplay && totalValue) {
        const qty = parseInt(qtyInput.value) || 0;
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

function validatePOForm() {
    const qty = parseInt(document.querySelector('input[name="quantity"]').value) || 0;
    if (qty <= 0) {
        alert('Please enter a valid quantity.');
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


