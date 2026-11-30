import java.util.Properties
plugins { id("com.android.application") }

val ks = Properties().apply {
    val f = rootProject.file("../keystore/keystore.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}

android {
    namespace = "su.lbs.lchat"
    compileSdk = 35
    defaultConfig {
        applicationId = "su.lbs.lchat.custom"
        minSdk = 24
        targetSdk = 35
        versionCode = 17
        versionName = "1.7-custom (2.8)"
    }
    signingConfigs {
        create("release") {
            storeFile = rootProject.file("../keystore/" + (ks.getProperty("storeFile") ?: "lchat-release.jks"))
            storePassword = ks.getProperty("storePassword")
            keyAlias = ks.getProperty("keyAlias")
            keyPassword = ks.getProperty("keyPassword")
        }
    }
    buildTypes {
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            signingConfig = signingConfigs.getByName("release")
        }
        debug { signingConfig = signingConfigs.getByName("release") }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
}

dependencies {
    implementation("androidx.webkit:webkit:1.12.1")
    implementation("androidx.core:core:1.13.1")
}
