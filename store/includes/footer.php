</main>
<!-- PREMIUM FOOTER -->
<footer class="footer-premium">
    <div class="footer-grid">
        <div class="footer-col">
            <a href="index.php" class="footer-logo">
                <img src="/logo.php" alt="KOS" style="height:24px;filter:brightness(1.5);">
                Kicks on the South
            </a>
            <p class="footer-desc">Premium sneaker boutique offering the most exclusive kicks, limited drops, and daily
                style. Step into greatness today.</p>
        </div>

        <div class="footer-col">
            <h4>About Us</h4>
            <ul class="footer-links">
                <li><a href="javascript:void(0)" onclick="openLegalModal('story')">Our Story</a></li>
                <li><a href="javascript:void(0)" onclick="openLegalModal('location')">Store Location</a></li>
            </ul>
        </div>

        <div class="footer-col">
            <h4>Customer Care</h4>
            <ul class="footer-links">
                <li><a href="https://www.facebook.com/KicksOnTheSouth" target="_blank" rel="noopener noreferrer">Contact
                        Us</a></li>
                <li><a href="javascript:void(0)" onclick="openLegalModal('faqs')">FAQs</a></li>
            </ul>
        </div>

        <div class="footer-col">
            <h4>Legal</h4>
            <ul class="footer-links">
                <li><a href="javascript:void(0)" onclick="openLegalModal('terms')">Terms & Conditions</a></li>
                <li><a href="javascript:void(0)" onclick="openLegalModal('privacy')">Privacy Policy</a></li>
                <li><a href="javascript:void(0)" onclick="openLegalModal('cookies')">Cookie Policy</a></li>
            </ul>
        </div>
    </div>

    <div class="footer-bottom">
        <div class="copyright">
            &copy; <?php echo date('Y'); ?> Kicks on the South &mdash; All rights reserved.
        </div>
        <div class="social-links">
            <a href="https://www.facebook.com/KicksOnTheSouth" target="_blank" rel="noopener noreferrer"
                title="Facebook"><i class="fab fa-facebook-f"></i></a>
            <a href="https://www.instagram.com/kicksonthesouth2.0/" target="_blank" rel="noopener noreferrer"
                title="Instagram"><i class="fab fa-instagram"></i></a>
            <a href="https://www.tiktok.com/@kicks_on_the_south" target="_blank" rel="noopener noreferrer"
                title="TikTok"><i class="fab fa-tiktok"></i></a>
        </div>
    </div>
</footer>

<!-- LEGAL MODAL POPUP -->
<div id="legalModal" class="legal-modal-overlay" style="display:none;" onclick="closeLegalModal(event)">
    <div class="legal-modal-content" onclick="event.stopPropagation()">
        <div class="legal-modal-header">
            <h3 id="legalModalTitle">Terms & Conditions</h3>
            <button type="button" class="legal-modal-close" onclick="closeLegalModal()">&times;</button>
        </div>
        <div class="legal-modal-body" id="legalModalBody">
            <!-- Rendered dynamically -->
        </div>
    </div>
</div>

<script>
    const legalContent = {
        story: {
            title: "Our Story",
            body: `
            <h4>Welcome to Kicks on the South</h4>
            <p>Kicks on the South is a sneaker and streetwear store based in Muntinlupa City, offering a selection of OEM sneakers, stylish colorways, and everyday streetwear essentials at accessible prices.</p>
            <p>Founded on a passion for sneaker culture, Kicks on the South aims to provide a convenient shopping experience, a selection of OEM sneakers and streetwear essentials, and responsive customer service.</p>
        `
        },
        location: {
            title: "Store Location",
            body: `
            <h4>Physical Store Address</h4>
            <p>Visit our store at:</p>
            <p style="background:rgba(255,255,255,0.05); padding:12px 16px; border-radius:8px; border:1px solid var(--border-color); color:#fff; font-weight:700;">
                <i class="fas fa-map-marker-alt" style="color:var(--accent-primary); margin-right:8px;"></i>
                P3 Blk 16 Lot 34, Southville 3, Poblacion, Muntinlupa City
            </p>
            <p>Drop by our shop to explore sneaker drops, size fitting, and in-store inquiries!</p>
        `
        },
        faqs: {
            title: "Frequently Asked Questions (FAQs)",
            body: `
            <h4>Q: What payment methods do you accept?</h4>
            <p>We accept <strong>Online Payments Only</strong> (GCash and Maya) for product purchases. Product items require online payment before processing.</p>

            <h4>Q: How is shipping handled and paid?</h4>
            <p>Delivery is fulfilled via <strong>Lalamove</strong>. While product payment is online, the shipping fee is paid via <strong>Cash on Delivery (COD)</strong> directly to the Lalamove rider upon delivery.</p>
            
            <h4>Q: Where is your store located?</h4>
            <p>Our store address is P3 Blk 16 Lot 34, Southville 3, Poblacion, Muntinlupa City.</p>
            
            <h4>Q: How do I contact customer support?</h4>
            <p>You can message us directly on our official Facebook Page (<a href="https://www.facebook.com/KicksOnTheSouth" target="_blank" style="color:var(--accent-primary); text-decoration:none; font-weight:700;">Kicks on the South</a>).</p>
            
        `
        },
        terms: {
            title: "Terms & Conditions",
            body: `
            <h4>1. Acceptance of Terms</h4>
            <p>By accessing and placing an order on Kicks on the South, you agree to be bound by these Terms & Conditions. All transactions and store policies are governed under applicable local laws.</p>
            
           <h4>2. Product Information & Inventory</h4>
<p>Kicks on the South offers OEM (Original Equipment Manufacturer) sneakers and other streetwear items. Product prices, availability, and promotional offers are subject to change based on current inventory and store updates.</p>
            <h4>3. Orders & Payment</h4>
            <p>Orders submitted through the storefront require verified online payment before processing and dispatch by our staff. Cash on Delivery (COD) is not accepted.</p>
      
        `
        },
        privacy: {
            title: "Privacy Policy",
            body: `
            <h4>1. Data Collection</h4>
            <p>We collect essential personal information such as your name, delivery address, phone number, and email address solely for processing your sneaker orders and providing customer support.</p>
            
            <h4>2. Information Protection</h4>
            <p>Your personal data is encrypted and securely stored. Kicks on the South never sells, rents, or shares your personal details with unauthorized third parties.</p>
            
            <h4>3. Order Notifications</h4>
            <p>We use your contact details to provide order status updates, delivery alerts, and important transaction receipts.</p>
        `
        },
        cookies: {
            title: "Cookie Policy",
            body: `
            <h4>1. Essential Session Cookies</h4>
            <p>Kicks on the South uses functional cookies to maintain your shopping cart, preserve customer login sessions, and remember your dark/light theme preference.</p>
            
            <h4>2. Security & Performance</h4>
            <p>Cookies help ensure secure form submissions and protect against unauthorized automated access.</p>
            
            <h4>3. Managing Cookies</h4>
            <p>You can adjust your browser settings to clear or block cookies at any time, though certain features like persistent shopping cart items may require active session cookies.</p>
        `
        }
    };

    function openLegalModal(type) {
        const modal = document.getElementById('legalModal');
        const titleEl = document.getElementById('legalModalTitle');
        const bodyEl = document.getElementById('legalModalBody');

        if (legalContent[type]) {
            titleEl.textContent = legalContent[type].title;
            bodyEl.innerHTML = legalContent[type].body;
            modal.style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }
    }

    function closeLegalModal(e) {
        const modal = document.getElementById('legalModal');
        modal.style.display = 'none';
        document.body.style.overflow = '';
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeLegalModal();
        }
    });
</script>

<!-- LOGOUT CONFIRMATION MODAL -->
<div id="logoutModal" class="legal-modal-overlay" style="display:none;" onclick="closeLogoutModal(event)">
    <div class="legal-modal-content logout-modal-card" style="max-width:380px; text-align:center; padding:0; overflow:hidden;" onclick="event.stopPropagation()">
        <div style="padding:28px 24px 16px; display:flex; flex-direction:column; align-items:center;">
            <div style="width:54px; height:54px; border-radius:50%; background:rgba(176,0,32,0.12); border:1px solid rgba(176,0,32,0.3); display:flex; align-items:center; justify-content:center; margin-bottom:14px; color:#ff6b6b; font-size:1.35rem;">
                <i class="fas fa-sign-out-alt"></i>
            </div>
            <h3 style="margin:0 0 6px; font-size:1.15rem; font-weight:800; color:#ffffff; letter-spacing:-0.01em;">Log Out</h3>
            <p style="margin:0; font-size:0.85rem; color:#a1a1aa; line-height:1.45;">Are you sure you want to log out of your account?</p>
        </div>
        <div style="display:flex; gap:10px; padding:0 24px 24px;">
            <button type="button" onclick="closeLogoutModal()"
                style="flex:1; padding:10px 16px; border:1px solid rgba(255,255,255,0.14); border-radius:10px; background:#202020; color:#d4d4d8; font-size:0.82rem; font-weight:700; cursor:pointer; transition:all 0.2s ease;"
                onmouseover="this.style.background='#282828'; this.style.color='#fff';"
                onmouseout="this.style.background='#202020'; this.style.color='#d4d4d8';">Cancel</button>
            <button type="button" onclick="proceedLogout()"
                style="flex:1; padding:10px 16px; border:none; border-radius:10px; background:var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%)); color:#fff; font-size:0.82rem; font-weight:800; cursor:pointer; box-shadow:0 4px 14px rgba(176,0,32,0.35); transition:all 0.2s ease;"
                onmouseover="this.style.filter='brightness(1.15)';"
                onmouseout="this.style.filter='brightness(1)';">Log Out</button>
        </div>
    </div>
</div>

<script>
    function openLogoutModal() {
        const modal = document.getElementById('logoutModal');
        if (!modal) return;
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }

    function closeLogoutModal() {
        const modal = document.getElementById('logoutModal');
        if (!modal) return;
        modal.style.display = 'none';
        document.body.style.overflow = '';
    }

    function proceedLogout() {
        window.location.href = 'logout.php';
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeLogoutModal();
        }
    });
</script>

</body>

</html>