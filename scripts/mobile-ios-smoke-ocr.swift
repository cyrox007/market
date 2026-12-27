// Local system Vision OCR; never uploads an image or uses a third-party service.
import Foundation
import Vision

guard CommandLine.arguments.count == 2 else {
    FileHandle.standardError.write(Data("Usage: mobile-ios-smoke-ocr screenshot.png\n".utf8))
    exit(2)
}
do {
    let request = VNRecognizeTextRequest()
    request.recognitionLevel = .accurate
    let supported = try request.supportedRecognitionLanguages()
    guard supported.contains("ru-RU") else {
        throw NSError(domain: "MarketSimulatorProof", code: 2,
                      userInfo: [NSLocalizedDescriptionKey: "Native Vision Russian OCR unavailable"])
    }
    request.recognitionLanguages = ["ru-RU", "en-US"].filter { supported.contains($0) }
    request.usesLanguageCorrection = true
    let url = URL(fileURLWithPath: CommandLine.arguments[1])
    try VNImageRequestHandler(url: url, options: [:]).perform([request])
    let observations = (request.results ?? []).sorted {
        $0.boundingBox.midY > $1.boundingBox.midY
    }
    let text = observations.compactMap { $0.topCandidates(1).first?.string }
    let data = try JSONSerialization.data(withJSONObject: text)
    FileHandle.standardOutput.write(data)
} catch {
    FileHandle.standardError.write(Data(("Native Vision OCR: \(error.localizedDescription)\n").utf8))
    exit(1)
}
