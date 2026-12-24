<?php
/**
 * Privacy policy (public). Google asks for this address before "Sign in with Google" can be
 * published. Keep it true to what the code does (app/bootstrap.php, app/google.php, auth/), and
 * keep the English and the Indonesian text saying the same thing.
 */
require __DIR__ . '/app/bootstrap.php';

auth_start(t('Privacy policy'), ['wide' => true]);
?>
        <div>
            <h1 class="auth__title"><?= te('Privacy policy') ?></h1>
            <p class="auth__sub"><?= te('Last updated {date}', ['date' => '24 ' . month_name(12) . ' 2026']) ?></p>
        </div>

<?php if (lang() === 'id'): ?>
        <div class="legal">
            <p>Finote adalah aplikasi keuangan pribadi yang dibuat sebagai proyek mahasiswa oleh Team Deadliners.
                Halaman ini menjelaskan apa saja yang disimpan Finote tentang kamu dan alasannya. Finote tidak menjual
                datamu, tidak menampilkan iklan, dan tidak memakai pelacakan atau analitik.</p>

            <h2>Yang disimpan Finote</h2>
            <ul>
                <li><strong>Akunmu:</strong> nama, username, alamat email, dan kata sandi. Kata sandi hanya disimpan sebagai
                    hash satu arah, jadi tidak ada yang bisa membacanya.</li>
                <li><strong>Yang kamu catat:</strong> akun, transaksi, transfer, kategori, anggaran, target tabungan,
                    dan utang. Semuanya milik akunmu dan tidak bisa dilihat pengguna lain.</li>
                <li><strong>Masuk dengan Google:</strong> kalau kamu memakainya, Finote menerima ID akun Google, alamat
                    email, dan namamu, tidak lebih. Finote tidak pernah melihat kata sandi Google-mu dan tidak punya
                    akses ke Gmail, Drive, atau kontakmu.</li>
                <li><strong>Catatan keamanan:</strong> saat ada yang mencoba masuk, membuat akun, atau mereset kata
                    sandi, Finote mencatat email atau username yang diketik, alamat jaringan (IP), dan waktunya, untuk mencegah orang
                    menebak-nebak kata sandi. Catatan ini dihapus setelah satu hari.</li>
                <li><strong>Formulir yang disimpan:</strong> supaya tidak ada yang tersimpan dobel, Finote mencatat nomor acak
                    dan hash dari tiap formulir yang kamu simpan. Catatan lama dibersihkan sendiri.</li>
                <li><strong>Unduhan aplikasi Windows:</strong> Finote mencatat nomor akunmu dan waktunya, supaya jatah
                    unduhan server tidak habis. Catatan ini dihapus setelah bulan itu berakhir.</li>
                <li><strong>Reset kata sandi:</strong> kode 6 digit hanya disimpan sebagai hash dan hanya bisa dipakai
                    sekali, selama 10 menit. Email reset dikirim lewat Gmail.</li>
                <li><strong>Aplikasi AI:</strong> kalau kamu menyambungkan aplikasi AI seperti Claude (Pengaturan → AI),
                    aplikasi itu hanya bisa membaca dan mencatat data Finote-mu setelah kamu menekan Izinkan. Finote menyimpan
                    nama aplikasinya, kapan terakhir dipakai, dan hash token aksesnya. Yang dilihat aplikasi itu diurus oleh
                    pembuatnya menurut kebijakan privasinya sendiri. Kamu bisa memutusnya kapan saja.</li>
            </ul>

            <h2>Cookie</h2>
            <p>Dua cookie menjaga kamu tetap masuk: satu untuk kunjungan ini, dan satu lagi supaya kamu tidak harus masuk
                ulang saat server Finote dimulai ulang. Keduanya hilang saat browser ditutup, kecuali kalau kamu mencentang
                “Tetap masuk”: cookie yang kedua lalu membuatmu tetap masuk sampai kamu keluar. Finote hanya menyimpan
                hash-nya. Cookie ketiga mengingat bahasa yang kamu pilih, dan cookie keempat bahwa menu di samping kamu
                kecilkan; keduanya hanya ada kalau kamu melakukannya. Tidak ada cookie iklan atau pelacakan.</p>

            <h2>Yang ada di perangkatmu</h2>
            <p>Finote sebagai aplikasi di HP atau komputer adalah website yang sama di jendelanya sendiri. Yang tersimpan
                di perangkatmu hanya hal kecil: bahasa, tampilan terang atau gelap, ukuran jendela, dan apakah ajakan
                memasang sudah ditutup.</p>
            <p>Yang kamu ketik tetapi belum tersimpan di Finote juga ditaruh di perangkatmu, supaya tidak hilang saat sinyal
                putus atau halaman tertutup. Isinya terkunci: hanya bisa dibaca selama kamu masuk di perangkat itu, dan
                dihapus begitu tersimpan atau kamu buang. Kata sandi tidak pernah ikut disimpan. Kalau kamu memilih “Tetap
                masuk”, nama akun dan kategorimu juga ada di sana, supaya kamu bisa mencatat tanpa koneksi. Catatan dan angka
                yang sudah tersimpan hanya ada di server.</p>

            <h2>Tempat datamu disimpan</h2>
            <p>Aplikasi berjalan di Render dan databasenya di Supabase, keduanya di Singapura. Font berasal dari
                Google Fonts, sedangkan grafik dan ikon dari jsDelivr. Browsermu memuat file-file itu langsung, jadi
                layanan tersebut melihat alamat jaringanmu.</p>
            <p>Kalau kamu punya akun dalam mata uang lain atau kripto, Finote mengambil kurs terbaru dari Coinbase atau
                CoinGecko. Permintaan itu datang dari server Finote dan tidak berisi apa pun tentang kamu.</p>

            <h2>Pilihanmu</h2>
            <ul>
                <li>Hubungkan atau putuskan Google di <em>Pengaturan → Keamanan</em>. Kamu juga bisa menghapus Finote
                    dari daftar koneksi pihak ketiga di Akun Google-mu.</li>
                <li><strong>Hapus akun Finote</strong> di <em>Pengaturan → Keamanan</em> langsung menghapus akunmu
                    beserta semua isinya.</li>
            </ul>

            <h2>Pertanyaan</h2>
            <p>Tanyakan ke Team Deadliners, atau kirim email ke alamat dukungan yang tertera untuk Finote di layar
                masuk Google.</p>
        </div>
<?php else: ?>
        <div class="legal">
            <p>Finote is a personal finance app made as a student project by Team Deadliners. This page explains
                what Finote keeps about you and why. Finote does not sell your data, show ads, or use tracking
                or analytics.</p>

            <h2>What Finote keeps</h2>
            <ul>
                <li><strong>Your account:</strong> your name, username, email address and password. The password is stored
                    only as a one-way hash, so nobody can read it.</li>
                <li><strong>What you record:</strong> your accounts, transactions, transfers, categories, budgets,
                    savings goals and debts. They belong to your account and other users can't see them.</li>
                <li><strong>Sign in with Google:</strong> if you use it, Finote receives your Google account ID,
                    email address and name, and nothing else. Finote never sees your Google password and has no
                    access to your Gmail, Drive or contacts.</li>
                <li><strong>Security records:</strong> when someone tries to sign in, create an account or reset a
                    password, Finote notes the email or username typed, the network (IP) address and the time, to stop password
                    guessing. These notes are removed after one day.</li>
                <li><strong>Saved forms:</strong> so that nothing is saved twice, Finote notes a random number and a hash of
                    each form you save. Old notes are cleaned up by themselves.</li>
                <li><strong>Downloads of the Windows app:</strong> Finote notes your account number and the time, so that
                    the server's allowance for downloads lasts. These notes are removed once the month is over.</li>
                <li><strong>Password reset:</strong> the 6-digit code is stored only as a hash and works once, for
                    10 minutes. Reset emails are sent through Gmail.</li>
                <li><strong>AI apps:</strong> if you connect an AI app such as Claude (Settings → AI), it can read and
                    record your Finote data only after you press Allow. Finote keeps the app's name, when it was last
                    used and a hash of its access token. What the app sees is handled by its maker under its own
                    privacy policy. You can disconnect it any time.</li>
            </ul>

            <h2>Cookies</h2>
            <p>Two cookies keep you signed in: one for this visit, and one so that you don't have to sign in again when
                Finote's server restarts. Both go when you close the browser, unless you tick “Keep me signed in”: the
                second one then keeps you signed in until you sign out. Finote stores only a hash of it. A third one
                remembers the language you picked, and a fourth that you collapsed the menu at the side; both are there
                only if you did. There are no advertising or tracking cookies.</p>

            <h2>What is on your device</h2>
            <p>Finote as an app on your phone or computer is the same website in a window of its own. Your device keeps
                only small things: the language, light or dark, the window's size, and whether the card about installing
                was closed.</p>
            <p>What you typed but is not saved in Finote yet is put on your device as well, so that it isn't lost when the
                signal drops or the page closes. It is locked: it can only be read while you are signed in on that device,
                and it is deleted as soon as it is saved or you throw it away. Passwords are never kept. If you chose “Keep me
                signed in”, the names of your accounts and categories are there too, so that you can write something down
                without a connection. Records and figures that are saved are only on the server.</p>

            <h2>Where your data lives</h2>
            <p>The app runs on Render and the database on Supabase, both in Singapore. Fonts come from Google
                Fonts, and the charts and icons from jsDelivr. Your browser loads those files directly, so those
                services see your network address.</p>
            <p>If you have an account in another currency or crypto, Finote gets the newest rates from Coinbase or CoinGecko.
                That request comes from Finote's server and says nothing about you.</p>

            <h2>Your choices</h2>
            <ul>
                <li>Connect or disconnect Google in <em>Settings → Security</em>. You can also remove Finote from
                    the third-party connections in your Google Account.</li>
                <li><strong>Delete account</strong> in <em>Settings → Security</em> removes your account and
                    everything in it straight away.</li>
            </ul>

            <h2>Questions</h2>
            <p>Ask Team Deadliners, or write to the support email shown for Finote on Google's sign-in screen.</p>
        </div>
<?php endif; ?>

        <p class="auth__switch"><a class="fw-700" href="<?= url('index.php') ?>"><?= te('Back to Finote') ?></a></p>
<?php auth_end(false); ?>
