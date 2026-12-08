@extends('layouts.site')

@section('content')

<section class="section">
  <div class="container">
    <h1 class="title">Contact Us</h1>
    <p class="subtitle">Have a question? We'd love to hear from you.</p>

    <form id="contactForm">

      <!-- Honeypot: hidden from humans, bots tend to fill every field -->
      <div style="display:none" aria-hidden="true">
        <label class="label" for="website">Website</label>
        <input class="input" type="text" name="website" id="website" tabindex="-1" autocomplete="off">
      </div>

      <div class="field">
        <label class="label">Name</label>
        <div class="control">
          <input class="input" name="name" required>
        </div>
      </div>

      <div class="field">
        <label class="label">Email</label>
        <div class="control">
          <input class="input" type="email" name="email" required>
        </div>
      </div>

      <div class="field">
        <label class="label">Subject</label>
        <div class="control">
          <input class="input" name="subject">
        </div>
      </div>

      <div class="field">
        <label class="label">Message</label>
        <div class="control">
          <textarea class="textarea" name="message" required></textarea>
        </div>
      </div>

      <div class="field">
        <label class="label" id="captchaLabel" for="captcha">Spam check: what is {{ $captcha_a }} + {{ $captcha_b }}?</label>
        <div class="control">
          <input class="input" type="text" name="captcha" id="captcha" inputmode="numeric" pattern="[0-9]*" required>
        </div>
      </div>

      <button class="button is-primary">
        Send Message
      </button>

    </form>

    <div id="formStatus" class="mt-4"></div>

  </div>
</section>

<script>
document.getElementById('contactForm')
.addEventListener('submit', async function(e) {
  e.preventDefault();

  const status = document.getElementById('formStatus');
  status.innerHTML = ''; // Clear previous status

  const res = await fetch('/contact', {
    method: 'POST',
    body: new FormData(this)
  });

  const data = await res.json();

  // Every response may carry a fresh captcha question (after a wrong
  // guess, and after a successful send). Update the label via
  // textContent with Number()-cast values — never raw HTML — and clear
  // the answer field.
  if (data.captcha && Number.isFinite(Number(data.captcha.a)) && Number.isFinite(Number(data.captcha.b))) {
    const label = document.getElementById('captchaLabel');
    if (label) {
      label.textContent = 'Spam check: what is ' + Number(data.captcha.a) + ' + ' + Number(data.captcha.b) + '?';
    }
    const captchaInput = this.querySelector('[name="captcha"]');
    if (captchaInput) {
      captchaInput.value = '';
    }
  }

  if (res.ok && data.success) {
    status.innerHTML = '<div class="notification is-success">Message sent! We will get back to you shortly.</div>';
    this.reset();
  } else {
    status.innerHTML = '<div class="notification is-danger">' + (data.error || 'An unknown error occurred.') + '</div>';
  }
});
</script>

@endsection