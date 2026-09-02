<!DOCTYPE html>
<html>

<head>
    <title>Razorpay Payment</title>
</head>

<body>

    <h2>Pay ₹500</h2>

    <button id="pay-btn">Pay Now</button>

    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>

    <script>
        var options = {
            key: "{{ env('RAZORPAY_KEY') }}",
            amount: 50000,
            currency: "INR",
            name: "My Laravel Project",
            description: "Test Payment",
            handler: function(response) {
                alert("Payment Successful");
                console.log(response);
            }
        };

        var rzp = new Razorpay(options);

        document.getElementById('pay-btn').onclick = function(e) {
            rzp.open();
            e.preventDefault();
        }
    </script>

</body>

</html>
